<?php

namespace App\Payments;

use App\Shared\Backlog;
use App\Shared\RequestIdSubscriber;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Saves refunds and sends them to the provider. The only code that queries the refunds table,
 * apart from PaymentStore.
 */
final class RefundService
{
    // How long a refund is left alone after an attempt, so that no other worker sends it too.
    private const RETRY_EVERY = '+30 seconds';
    // The same rule as in PaymentSettler.
    private const MAX_UNANSWERED = 3;

    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
        private readonly PaymentProvider $provider,
        private readonly RequestIdSubscriber $requestIds,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Saves a pending refund, due at once. sendDue() sends it.
     *
     * Call it in the transaction that decides the runner gets their money back.
     *
     * @throws \Doctrine\DBAL\Exception\UniqueConstraintViolationException If the payment
     *         already has a refund (uq_refunds_payment_id).
     */
    public function create(int $paymentId, int $amountCents): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO refunds (payment_id, request_key, amount_cents, status, created_at, next_attempt_at)
                VALUES (:payment_id, :request_key, :amount_cents, 'pending', :now, :now);
                SQL,
            [
                'payment_id' => $paymentId,
                // Saved before the provider sees it, so every attempt uses the same key and
                // the runner can't be refunded twice.
                'request_key' => Uuid::v4()->toRfc4122(),
                'amount_cents' => $amountCents,
                'now' => $this->timestamp($this->clock->now()),
            ],
        );
    }

    /**
     * @return string|null "pending", "sent" or "refused" (ck_refunds_status_valid). Null if the
     *                     payment has no refund.
     */
    public function statusFor(int $paymentId): ?string
    {
        $status = $this->db->fetchOne(
            <<<'SQL'
                SELECT
                    status
                FROM refunds
                WHERE payment_id = :payment_id;
                SQL,
            ['payment_id' => $paymentId],
        );

        return false === $status ? null : $status;
    }

    /**
     * Sends every refund that is due when the call starts to the provider, the longest waiting
     * first.
     *
     * A refund that fails is logged, and is due again in 30 seconds. After 3 calls in a row
     * without an answer the method returns, as PaymentSettler::settleDue() does. A refusal is an
     * answer: that refund becomes refused and isn't tried again. Someone has to settle it by
     * hand, as docs/design.md describes.
     *
     * Concurrency: Call outside a transaction. Safe to run in several workers: each claims
     * different refunds. If a worker dies after the provider refunded, the refund is sent again
     * with the same key, which the provider recognises.
     *
     * @see \App\Tests\Payments\RefundServiceTest::testASecondWorkerClaimsAnotherRefundWithoutWaiting()
     * @see \App\Tests\Payments\RefundServiceTest::testCrashAfterRefundingRepeatsWithTheSameKey()
     *
     * @param (\Closure(): bool)|null $shouldStop Asked before each refund; true ends the call early.
     *
     * @return int How many were sent.
     *
     * @throws \Throwable If the database can't be queried.
     */
    public function sendDue(?\Closure $shouldStop = null): int
    {
        // Fixed for the whole call, so that it tries each refund once at most and always ends.
        $dueBy = $this->clock->now();
        $sent = 0;
        $unanswered = 0;
        while ($unanswered < self::MAX_UNANSWERED && (null === $shouldStop || !$shouldStop())) {
            $refund = $this->claimDue($dueBy);
            if (null === $refund) {
                break;
            }

            try {
                if ($this->requestIds->runAs($refund['request_id'], fn (): bool => $this->send($refund))) {
                    ++$sent;
                }
                // Also when sending failed in another way: the provider did answer.
                $unanswered = 0;
            } catch (ProviderUnavailable) {
                ++$unanswered; // send() has logged it.
            }
        }

        return $sent;
    }

    /**
     * Pending refunds, for the logs (NFR-12). Refused ones are in refusedBacklog().
     */
    public function backlog(): Backlog
    {
        return $this->backlogOf('pending');
    }

    /**
     * Refunds that wait for a person, for the logs (NFR-12).
     */
    public function refusedBacklog(): Backlog
    {
        return $this->backlogOf('refused');
    }

    /**
     * @return array<int, int> ID of each refused refund => payment ID.
     */
    public function refused(): array
    {
        return $this->db->fetchAllKeyValue(<<<'SQL'
            SELECT
                id,
                payment_id
            FROM refunds
            WHERE status = 'refused'
            ORDER BY id;
            SQL);
    }

    private function backlogOf(string $status): Backlog
    {
        return Backlog::fromRow($this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    count(*) AS count,
                    min(created_at) AS oldest
                FROM refunds
                WHERE status = :status;
                SQL,
            ['status' => $status],
        ), $this->clock->now());
    }

    /**
     * @param array{id: int, payment_id: int, request_key: string, amount_cents: int, charge_key: string, request_id: string|null} $refund
     *
     * @return bool False if it failed in a way that says nothing about the other refunds.
     *
     * @throws ProviderUnavailable If the refund isn't known to have happened.
     */
    private function send(#[\SensitiveParameter] array $refund): bool
    {
        $ids = ['refund_id' => $refund['id'], 'payment_id' => $refund['payment_id']];
        try {
            try {
                $this->provider->refund($refund['request_key'], $refund['charge_key'], $refund['amount_cents']);
            } catch (RefundRefused $e) {
                $this->markRefused($refund['id']);
                $this->logger->error('The provider refused a refund', $ids + ['exception' => $e]);

                return false;
            }
            // Only now. Marked before the call, a crash in between would lose the refund.
            $this->markSent($refund['id']);
            $this->logger->info('Sent a refund', $ids);

            return true;
        } catch (ProviderUnavailable $e) {
            $this->logger->warning('No answer to a refund', $ids + ['exception' => $e]);

            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Could not send a refund', $ids + ['exception' => $e]);

            return false;
        }
    }

    /**
     * Takes the pending refund that has been due the longest, and puts off its next attempt, in
     * the same way as PaymentStore::claimDue().
     *
     * @return array{id: int, payment_id: int, request_key: string, amount_cents: int, charge_key: string, request_id: string|null}|null
     *         Null if none was due by then.
     */
    private function claimDue(\DateTimeImmutable $dueBy): ?array
    {
        $refund = $this->db->fetchAssociative(
            <<<'SQL'
                UPDATE refunds AS r
                SET next_attempt_at = :next
                FROM payments AS p
                WHERE p.id = r.payment_id
                    AND r.id = (
                        SELECT
                            id
                        FROM refunds
                        WHERE status = 'pending'
                            AND next_attempt_at <= :due_by
                        ORDER BY next_attempt_at, id
                        LIMIT 1
                        FOR UPDATE SKIP LOCKED
                    )
                RETURNING r.id, r.payment_id, r.request_key, r.amount_cents, p.request_key AS charge_key, p.request_id;
                SQL,
            [
                'due_by' => $this->timestamp($dueBy),
                'next' => $this->timestamp($this->clock->now()->modify(self::RETRY_EVERY)),
            ],
        );

        return false === $refund ? null : $refund;
    }

    private function markSent(int $id): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                UPDATE refunds
                SET status = 'sent',
                    sent_at = :now
                WHERE id = :id
                    AND status = 'pending';
                SQL,
            ['id' => $id, 'now' => $this->timestamp($this->clock->now())],
        );
    }

    private function markRefused(int $id): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                UPDATE refunds
                SET status = 'refused'
                WHERE id = :id
                    AND status = 'pending';
                SQL,
            ['id' => $id],
        );
    }

    private function timestamp(\DateTimeImmutable $time): string
    {
        return $time->format('Y-m-d\TH:i:s.uP');
    }
}
