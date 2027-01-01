<?php

namespace App\Registration;

use App\Accounts\AccountRepository;
use App\Events\EventCatalog;
use App\Events\SpotCounter;
use App\Notifications\Outbox;
use App\Payments\Payment;
use App\Payments\PaymentStatus;
use App\Payments\PaymentStore;
use App\Payments\ProviderResult;
use App\Payments\RefundService;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Turns the provider's answer about a payment into a registration, a refund or a failed
 * payment.
 */
final class RegistrationFinisher
{
    public function __construct(
        private readonly Connection $db,
        private readonly PaymentStore $payments,
        private readonly RefundService $refunds,
        private readonly SpotCounter $spots,
        private readonly HoldExpirer $expirer,
        private readonly EventCatalog $events,
        private readonly AccountRepository $accounts,
        private readonly Outbox $outbox,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Records the result of a payment and everything that follows from it, including the
     * email (RUN-6, SYS-4, NFR-3).
     *
     * A charged payment gets the spot of its hold. If the hold has ended, it gets a new spot,
     * or a full refund when the race is sold out. After a failed payment the participant can
     * be registered again, and the hold is expired if its 10 minutes are over (D-24, D-25).
     *
     * Two problems are logged as errors and don't change the outcome: a charge for a payment that
     * already failed, which is not refunded automatically, and a hold that could not be expired,
     * which app:worker tries again in its next round.
     *
     * Concurrency: Call outside a transaction, after the provider has answered. Safe to repeat:
     * only the first call changes anything, and the others return its outcome, whatever result
     * they bring. It locks the order's hold first, so it takes turns with an expiry.
     *
     * @see \App\Tests\Registration\RegistrationConcurrencyTest::testFinishingOnePaymentFromSeveralProcesses()
     * @see \App\Tests\Registration\RegistrationConcurrencyTest::testFinishRacingExpiry()
     *
     * @throws \LogicException If a charged payment has no pending registration. It then stays
     *                         pending.
     */
    public function finish(Payment $payment, ProviderResult $result): FinishOutcome
    {
        $charged = ProviderResult::Charged === $result;

        $this->db->beginTransaction();
        try {
            $hold = $this->lockHold($payment->orderId);

            $isFirst = $charged ? $this->payments->markPaid($payment->id) : $this->payments->markFailed($payment->id);
            if (!$isFirst) {
                $outcome = $this->firstOutcome($payment);
                // The provider must never charge a key it declined or closed (D-19). If it did,
                // someone has to look into it, because the runner paid for nothing.
                if ($charged && FinishOutcome::Failed === $outcome) {
                    $this->logger->error('Charged for a payment marked failed', ['payment_id' => $payment->id, 'request_id' => $payment->requestId]);
                }

                return $outcome;
            }

            if ($charged) {
                $outcome = $this->confirmOrRefund($payment, $hold);
            } else {
                $this->deletePendingRegistration($payment->orderId);
                $outcome = FinishOutcome::Failed;
            }
            $this->db->commit();
        } finally {
            // "finally" also runs on return. Still open means already finished or an exception.
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
        }

        if (FinishOutcome::Failed === $outcome) {
            // The hold may have been kept only for this payment. This does nothing if it
            // still has time left.
            try {
                $this->expirer->expire($hold['id']);
            } catch (\Throwable $e) {
                // The result is already saved, so the caller must still hear it.
                $this->logger->error('Could not expire a hold', ['hold_id' => $hold['id'], 'exception' => $e]);
            }
        }

        return $outcome;
    }

    /**
     * @return array{id: int, distance_id: int, status: string, account_id: int}
     */
    private function lockHold(int $orderId): array
    {
        // OF h locks the hold only. After a wait, PostgreSQL reads the hold's new values but
        // not the order's, so nothing that can change may be read from orders here.
        $hold = $this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    h.id,
                    h.distance_id,
                    h.status,
                    o.account_id
                FROM holds AS h
                INNER JOIN orders AS o
                    ON o.id = h.order_id
                WHERE o.id = :order_id
                FOR UPDATE OF h;
                SQL,
            ['order_id' => $orderId],
        );

        return false !== $hold ? $hold : throw new \LogicException(sprintf('Order %d has no hold.', $orderId));
    }

    /**
     * What the call that finished this payment returned.
     */
    private function firstOutcome(Payment $payment): FinishOutcome
    {
        // $payment was read before it was finished, so its own status is out of date.
        if (PaymentStatus::Failed === $this->payments->findByRequestKey($payment->requestKey)?->status) {
            return FinishOutcome::Failed;
        }

        $orderStatus = $this->db->fetchOne(
            <<<'SQL'
                SELECT
                    status
                FROM orders
                WHERE id = :id;
                SQL,
            ['id' => $payment->orderId],
        );

        return 'refunded' === $orderStatus ? FinishOutcome::Refunded : FinishOutcome::Confirmed;
    }

    /**
     * @param array{id: int, distance_id: int, status: string, account_id: int} $hold
     */
    private function confirmOrRefund(Payment $payment, array $hold): FinishOutcome
    {
        $holdIsActive = 'active' === $hold['status'];

        // An active hold already counts its spot, even in the 2 extra minutes. For a late
        // payment the distance row is locked here and not last, because the rest depends on
        // whether there is a spot.
        if ($holdIsActive || $this->spots->takeSpot($hold['distance_id'])) {
            $this->confirmRegistration($payment->orderId);
            if ($holdIsActive) {
                $this->useHold($hold['id']);
            }
            $this->setOrderStatus($payment->orderId, 'completed');
            $this->queueEmail($payment, $hold, 'You are registered for %s', 'Your registration is confirmed.', 'Paid');

            return FinishOutcome::Confirmed;
        }

        $this->deletePendingRegistration($payment->orderId);
        $this->setOrderStatus($payment->orderId, 'refunded');
        $this->refunds->create($payment->id, $payment->amountCents);
        $this->queueEmail(
            $payment,
            $hold,
            'Your payment for %s is being refunded',
            'Your payment arrived after your spot had expired, and the race is now sold out. You are not registered, and you will get all your money back.',
            'Refund',
        );

        return FinishOutcome::Refunded;
    }

    private function confirmRegistration(int $orderId): void
    {
        $confirmed = $this->db->executeStatement(
            <<<'SQL'
                UPDATE registrations
                SET status = 'confirmed',
                    confirmed_at = :now
                WHERE order_id = :order_id
                    AND status = 'pending';
                SQL,
            ['order_id' => $orderId, 'now' => $this->clock->now()->format('Y-m-d\TH:i:s.uP')],
        );

        // Otherwise the payment would be paid with no registration and no refund.
        if (1 !== $confirmed) {
            throw new \LogicException(sprintf('Order %d has no pending registration to confirm.', $orderId));
        }
    }

    private function deletePendingRegistration(int $orderId): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                DELETE FROM registrations
                WHERE order_id = :order_id
                    AND status = 'pending';
                SQL,
            ['order_id' => $orderId],
        );
    }

    private function useHold(int $holdId): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                UPDATE holds
                SET status = 'used'
                WHERE id = :id
                    AND status = 'active';
                SQL,
            ['id' => $holdId],
        );
    }

    private function setOrderStatus(int $orderId, string $status): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                UPDATE orders
                SET status = :status
                WHERE id = :id;
                SQL,
            ['id' => $orderId, 'status' => $status],
        );
    }

    /**
     * @param array{id: int, distance_id: int, status: string, account_id: int} $hold
     * @param string $subject With %s for the event's name.
     */
    private function queueEmail(Payment $payment, array $hold, string $subject, string $message, string $amountLabel): void
    {
        $race = $this->events->distanceNames([$hold['distance_id']])[$hold['distance_id']];
        $recipient = $this->accounts->emailFor($hold['account_id'])
            ?? throw new \LogicException(sprintf('Account %d does not exist.', $hold['account_id']));
        $participantName = $this->db->fetchOne(
            <<<'SQL'
                SELECT
                    name
                FROM participants
                WHERE order_id = :order_id;
                SQL,
            ['order_id' => $payment->orderId],
        );

        $this->outbox->queue($recipient, sprintf($subject, $race['eventName']), implode("\n", [
            $message,
            '',
            'Event: '.$race['eventName'],
            'Distance: '.$race['distanceName'],
            'Date: '.$race['eventDate'],
            'Participant: '.$participantName,
            sprintf('%s: %d.%02d CAD', $amountLabel, intdiv($payment->amountCents, 100), $payment->amountCents % 100),
        ]));
    }
}
