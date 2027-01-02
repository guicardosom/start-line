<?php

namespace App\Registration;

use App\Events\SpotCounter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Ends overdue holds and returns their spots. The hold and its order become expired
 * (SYS-3, NFR-7).
 */
final class HoldExpirer
{
    // How long after its expiry a hold is kept while its payment is pending (D-25).
    private const KEPT_FOR = '2 minutes';

    public function __construct(
        private readonly Connection $db,
        private readonly SpotCounter $spots,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Expires one hold and releases its spot.
     *
     * A hold whose payment is still pending is kept until it is 2 minutes overdue (D-25).
     *
     * Concurrency: Call outside a transaction. Safe to repeat: the UPDATE checks the status,
     * so only one caller can end a hold.
     *
     * @see \App\Tests\Registration\HoldConcurrencyTest::testReleaseRacingExpiryReturnsTheSpotOnce()
     * @see \App\Tests\Registration\HoldConcurrencyTest::testExpiryRacingAPaymentStartKeepsTheHold()
     *
     * @return bool False if the hold isn't overdue or active, or is kept.
     */
    public function expire(int $holdId): bool
    {
        $now = $this->clock->now();

        $this->db->beginTransaction();
        try {
            // Checking the status in the UPDATE itself means only one caller can win.
            $hold = $this->db->fetchAssociative(
                <<<'SQL'
                    UPDATE holds
                    SET status = 'expired'
                    WHERE id = :id
                        AND status = 'active'
                        AND expires_at <= :now
                    RETURNING order_id, distance_id, expires_at;
                    SQL,
                ['id' => $holdId, 'now' => $now->format('Y-m-d\TH:i:s.uP')],
            );

            if (false === $hold) {
                return false;
            }

            // After the UPDATE, which waits for a payment that is being started. A query
            // made before it would miss that payment.
            $keptUntil = (new \DateTimeImmutable($hold['expires_at']))->modify('+'.self::KEPT_FOR);
            if ($now < $keptUntil && $this->hasPendingPayment($hold['order_id'])) {
                return false;
            }

            $this->db->executeStatement(<<<'SQL'
                UPDATE orders
                SET status = 'expired'
                WHERE id = :id;
                SQL, ['id' => $hold['order_id']]);
            // Last, so the busy distance row is locked as briefly as possible.
            $this->spots->releaseSpot($hold['distance_id']);
            $this->db->commit();

            return true;
        } finally {
            // Still open means nothing to expire, a kept hold or an exception.
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
        }
    }

    /**
     * Expires every hold that is overdue when the call starts, oldest first, except the ones
     * that expire() keeps.
     *
     * One that fails is logged and left for the next call.
     *
     * Concurrency: Each hold has its own transaction, so one failure doesn't undo the others.
     *
     * @see \App\Tests\Registration\WorkerTest::testOneFailureDoesNotStopTheRest()
     *
     * @param (\Closure(): bool)|null $shouldStop Asked before each hold; true ends the call early.
     *
     * @return int How many were expired.
     *
     * @throws \Throwable If the database can no longer be queried.
     */
    public function expireOverdue(int $batchSize = 500, ?\Closure $shouldStop = null): int
    {
        // Fixed for the whole call: with a moving "now", holds that keep falling due
        // could keep the loop going for ever.
        $cutoff = $this->clock->now()->format('Y-m-d\TH:i:s.uP');
        // Where the last batch ended. The next one starts after it, so a hold that
        // fails is not read again, and can't hold back the ones behind it.
        $afterExpiry = '-infinity';
        $afterId = 0;
        $expired = 0;

        do {
            $holds = $this->db->fetchAllAssociative(
                <<<'SQL'
                    SELECT
                        id,
                        expires_at
                    FROM holds
                    WHERE status = 'active'
                        AND expires_at <= :cutoff
                        AND (expires_at, id) > (:after_expiry, :after_id)
                    ORDER BY expires_at, id
                    LIMIT :limit;
                    SQL,
                ['cutoff' => $cutoff, 'after_expiry' => $afterExpiry, 'after_id' => $afterId, 'limit' => $batchSize],
                ['limit' => ParameterType::INTEGER],
            );

            // This assigns each row's values straight to the two cursor variables, which keep
            // the last row's values after the loop.
            foreach ($holds as ['id' => $afterId, 'expires_at' => $afterExpiry]) {
                if (null !== $shouldStop && $shouldStop()) {
                    return $expired;
                }

                try {
                    if ($this->expire($afterId)) {
                        ++$expired;
                    }
                } catch (\Throwable $e) {
                    $this->logger->error('Could not expire a hold', ['hold_id' => $afterId, 'exception' => $e]);
                    // If the database is gone, every other hold would fail too. This
                    // then throws, which ends the call instead of logging them all.
                    $this->db->fetchOne('SELECT 1');
                }
            }
        } while (\count($holds) === $batchSize);

        return $expired;
    }

    /**
     * Expires one account's overdue holds now, without waiting for the worker. One with a
     * pending payment may be kept, as in expire().
     *
     * Concurrency: Call outside a transaction: each hold is expired in its own.
     */
    public function expireOverdueForAccount(int $accountId): void
    {
        $holdIds = $this->db->fetchFirstColumn(
            <<<'SQL'
                SELECT
                    id
                FROM holds
                WHERE account_id = :account
                    AND status = 'active'
                    AND expires_at <= :now;
                SQL,
            ['account' => $accountId, 'now' => $this->clock->now()->format('Y-m-d\TH:i:s.uP')],
        );

        foreach ($holdIds as $holdId) {
            $this->expire($holdId);
        }
    }

    /**
     * Looks for the pending registration, which exists exactly while the payment is pending
     * (D-24). The payments table belongs to another module.
     */
    private function hasPendingPayment(int $orderId): bool
    {
        return false !== $this->db->fetchOne(
            <<<'SQL'
                SELECT
                    1
                FROM registrations
                WHERE order_id = :order_id
                    AND status = 'pending';
                SQL,
            ['order_id' => $orderId],
        );
    }
}
