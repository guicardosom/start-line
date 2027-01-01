<?php

namespace App\Registration;

use App\Payments\Payment;
use App\Payments\PaymentProvider;
use App\Payments\PaymentStatus;
use App\Payments\PaymentStore;
use App\Payments\ProviderUnavailable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Turns a held spot into a payment, and charges it.
 */
final class CheckoutService
{
    public function __construct(
        private readonly Connection $db,
        private readonly PaymentStore $payments,
        private readonly HoldExpirer $expirer,
        private readonly ClockInterface $clock,
        private readonly PaymentProvider $provider,
        private readonly RegistrationFinisher $finisher,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Pays for a held spot and registers the participant (RUN-4, RUN-5, D-7).
     *
     * Safe to repeat: an order that already has a payment is answered from what is saved,
     * without calling the provider, except that a new key may retry a failed payment.
     *
     * If the provider gives no answer, or its answer can't be saved, that is logged and the
     * outcome is Pending (D-19).
     *
     * Concurrency: Call outside a transaction. Of several requests for one order only one
     * gets Started, and only that one charges.
     *
     * Security: $accountId must come from the session, never from the request.
     *
     * @see \App\Tests\Registration\PaymentConcurrencyTest::testFiveIdenticalPaymentsChargeOnce()
     * @see \App\Tests\Registration\PaymentApiTest::testNoTransactionIsOpenDuringTheCharge()
     *
     * @param string $token Stands for the runner's card. It is never stored.
     */
    public function pay(int $accountId, int $orderId, ParticipantDetails $participant, #[\SensitiveParameter] string $requestKey, #[\SensitiveParameter] string $token): PayResult
    {
        $start = $this->start($accountId, $orderId, $participant, $requestKey);

        return match ($start->outcome) {
            CheckoutOutcome::Started => $this->charge($start->payment, $token),
            CheckoutOutcome::Existing => $this->savedResult($start->payment),
            CheckoutOutcome::NotFound => new PayResult(PayOutcome::NotFound),
            CheckoutOutcome::HoldNotActive => new PayResult(PayOutcome::HoldNotActive),
            CheckoutOutcome::AlreadyRegistered => new PayResult(PayOutcome::AlreadyRegistered),
            CheckoutOutcome::RegistrationInProgress => new PayResult(PayOutcome::RegistrationInProgress),
            CheckoutOutcome::KeyReused => new PayResult(PayOutcome::KeyReused),
        };
    }

    /**
     * Saves the participant, a pending registration that reserves them, and a pending
     * payment (RUN-4, D-7, D-24). It doesn't charge anyone.
     *
     * An overdue hold is refused and expired. Any other refusal changes nothing.
     *
     * Concurrency: Call outside a transaction. It locks the order's hold first, so payments,
     * a release and an expiry for one order take turns. Two orders can only meet at a unique
     * index: uq_registrations_distance_id_participant for the same person, or
     * uq_payments_request_key for the same key.
     *
     * Security: $accountId must come from the session, never from the request.
     *
     * @see \App\Tests\Registration\HoldConcurrencyTest::testParallelPaymentsForOneOrderStartOne()
     * @see \App\Tests\Registration\HoldConcurrencyTest::testSameParticipantFromTwoAccountsStartsOnePayment()
     * @see \App\Tests\Registration\HoldConcurrencyTest::testOneNewKeyOnTwoOrdersStartsOnePayment()
     */
    public function start(int $accountId, int $orderId, ParticipantDetails $participant, #[\SensitiveParameter] string $requestKey): CheckoutResult
    {
        $this->db->beginTransaction();
        try {
            $hold = $this->lockHold($accountId, $orderId);
            if (null === $hold) {
                return new CheckoutResult(CheckoutOutcome::NotFound);
            }

            // A repeated request gets its own payment back, whatever became of it (SYS-5).
            $sameKey = $this->payments->findByRequestKey($requestKey);
            if (null !== $sameKey) {
                return $sameKey->orderId === $orderId
                    ? new CheckoutResult(CheckoutOutcome::Existing, $sameKey)
                    : new CheckoutResult(CheckoutOutcome::KeyReused);
            }

            $latest = $this->payments->latestForOrder($orderId);
            if (null !== $latest && PaymentStatus::Failed !== $latest->status) {
                return new CheckoutResult(CheckoutOutcome::Existing, $latest);
            }

            if ('active' !== $hold['status']) {
                return new CheckoutResult(CheckoutOutcome::HoldNotActive);
            }

            // Read now and not at the start, because waiting for the lock takes time.
            $now = $this->clock->now();
            if ($now < new \DateTimeImmutable($hold['expires_at'])) {
                $participantId = $this->saveParticipant($orderId, $participant, $now);
                if (!$this->reserve($orderId, $participantId, $hold['distance_id'], $participant, $now)) {
                    return new CheckoutResult($this->whyNotReserved($hold['distance_id'], $participant));
                }

                $payment = $this->payments->start($orderId, $hold['price_cents'], $requestKey);
                if (null === $payment) {
                    // Another order took the key after we looked for it above.
                    return new CheckoutResult(CheckoutOutcome::KeyReused);
                }
                $this->db->commit();

                return new CheckoutResult(CheckoutOutcome::Started, $payment);
            }
        } finally {
            // "finally" also runs on return. Still open means refused or an exception, and
            // then the participant and the reservation must not stay behind.
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
        }

        // Only an overdue hold gets here. Expiring it now returns its spot at once.
        $this->expirer->expire($hold['id']);

        return new CheckoutResult(CheckoutOutcome::HoldNotActive);
    }

    private function charge(Payment $payment, #[\SensitiveParameter] string $token): PayResult
    {
        try {
            $result = $this->provider->charge($payment->requestKey, $payment->amountCents, $token);
        } catch (ProviderUnavailable $e) {
            // The runner may have been charged, so this is not a failure (D-19). The payment
            // stays pending until the provider has been asked what happened.
            $this->logger->warning('No answer to a charge', ['payment_id' => $payment->id, 'exception' => $e]);

            return new PayResult(PayOutcome::Pending);
        }

        try {
            return match ($this->finisher->finish($payment, $result)) {
                FinishOutcome::Failed => new PayResult(PayOutcome::Failed),
                FinishOutcome::Confirmed, FinishOutcome::Refunded => $this->paidResult($payment->orderId),
            };
        } catch (\Throwable $e) {
            // The provider has already answered, so an error page could make a charged runner
            // think that nothing happened. finish() has rolled back or committed by now, and
            // what it saved is what a repeat will be told.
            $this->logger->error('Could not save the result of a payment', ['payment_id' => $payment->id, 'request_id' => $payment->requestId, 'exception' => $e]);

            return new PayResult(PayOutcome::Pending);
        }
    }

    private function savedResult(Payment $payment): PayResult
    {
        return match ($payment->status) {
            PaymentStatus::Pending => new PayResult(PayOutcome::Pending),
            PaymentStatus::Failed => new PayResult(PayOutcome::Failed),
            PaymentStatus::Paid => $this->paidResult($payment->orderId),
        };
    }

    /**
     * A refunded payment stays "paid", so only the order tells the two apart.
     */
    private function paidResult(int $orderId): PayResult
    {
        $order = $this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    o.status,
                    r.id AS registration_id
                FROM orders AS o
                LEFT JOIN registrations AS r
                    ON r.order_id = o.id
                WHERE o.id = :id;
                SQL,
            ['id' => $orderId],
        );

        return 'refunded' === $order['status']
            ? new PayResult(PayOutcome::Refunded)
            : new PayResult(PayOutcome::Confirmed, $order['registration_id']);
    }

    /**
     * Security: The owner is part of the query (NFR-10).
     *
     * @return array{id: int, distance_id: int, status: string, expires_at: string, price_cents: int}|null
     *         Null if there is no such order or it belongs to someone else.
     */
    private function lockHold(int $accountId, int $orderId): ?array
    {
        // OF h locks the hold only. After a wait, PostgreSQL reads the hold's new values.
        $hold = $this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    h.id,
                    h.distance_id,
                    h.status,
                    h.expires_at,
                    o.price_cents
                FROM holds AS h
                INNER JOIN orders AS o
                    ON o.id = h.order_id
                WHERE o.id = :order_id
                    AND o.account_id = :account_id
                FOR UPDATE OF h;
                SQL,
            ['order_id' => $orderId, 'account_id' => $accountId],
        );

        return false === $hold ? null : $hold;
    }

    private function saveParticipant(int $orderId, ParticipantDetails $participant, \DateTimeImmutable $now): int
    {
        // An order has one participant, so a retry after a failed payment corrects the
        // details. No registration points at them then: it went with the failed payment.
        return $this->db->fetchOne(
            <<<'SQL'
                INSERT INTO participants (
                    order_id, name, normalized_name, birth_date,
                    emergency_contact_name, emergency_contact_phone, waiver_accepted_at
                )
                VALUES (:order_id, :name, :normalized_name, :birth_date, :contact_name, :contact_phone, :now)
                ON CONFLICT (order_id) DO UPDATE
                SET name = excluded.name,
                    normalized_name = excluded.normalized_name,
                    birth_date = excluded.birth_date,
                    emergency_contact_name = excluded.emergency_contact_name,
                    emergency_contact_phone = excluded.emergency_contact_phone,
                    waiver_accepted_at = excluded.waiver_accepted_at
                RETURNING id;
                SQL,
            [
                'order_id' => $orderId,
                'name' => $participant->name,
                'normalized_name' => $participant->normalizedName,
                'birth_date' => $participant->birthDate,
                'contact_name' => $participant->emergencyContactName,
                'contact_phone' => $participant->emergencyContactPhone,
                'now' => $now->format('Y-m-d\TH:i:s.uP'),
            ],
        );
    }

    /**
     * Saves the pending registration, so nobody else can pay for this person (D-24).
     *
     * @return bool False if the person already has a registration for this distance.
     */
    private function reserve(int $orderId, int $participantId, int $distanceId, ParticipantDetails $participant, \DateTimeImmutable $now): bool
    {
        // ON CONFLICT instead of catching the unique violation, which would abort the
        // transaction and write the name to PostgreSQL's log. If another checkout has the
        // same person uncommitted, this waits to see whether it commits.
        return false !== $this->db->fetchOne(
            <<<'SQL'
                INSERT INTO registrations (order_id, participant_id, distance_id, normalized_name, birth_date, status, created_at)
                VALUES (:order_id, :participant_id, :distance_id, :normalized_name, :birth_date, 'pending', :now)
                ON CONFLICT (distance_id, normalized_name, birth_date) WHERE status IN ('pending', 'confirmed') DO NOTHING
                RETURNING id;
                SQL,
            [
                'order_id' => $orderId,
                'participant_id' => $participantId,
                'distance_id' => $distanceId,
                'normalized_name' => $participant->normalizedName,
                'birth_date' => $participant->birthDate,
                'now' => $now->format('Y-m-d\TH:i:s.uP'),
            ],
        );
    }

    private function whyNotReserved(int $distanceId, ParticipantDetails $participant): CheckoutOutcome
    {
        $status = $this->db->fetchOne(
            <<<'SQL'
                SELECT
                    status
                FROM registrations
                WHERE distance_id = :distance_id
                    AND normalized_name = :normalized_name
                    AND birth_date = :birth_date
                    AND status IN ('pending', 'confirmed');
                SQL,
            [
                'distance_id' => $distanceId,
                'normalized_name' => $participant->normalizedName,
                'birth_date' => $participant->birthDate,
            ],
        );

        // No row means the other payment failed a moment ago. Trying again will then work,
        // which is also what "in progress" tells the runner.
        return 'confirmed' === $status ? CheckoutOutcome::AlreadyRegistered : CheckoutOutcome::RegistrationInProgress;
    }
}
