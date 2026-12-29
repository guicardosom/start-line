<?php

namespace App\Registration;

use App\Events\SpotCounter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class HoldExpirer
{
    public function __construct(
        private readonly Connection $db,
        private readonly SpotCounter $spots,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * True if this call expired the hold. False if it isn't overdue or active.
     */
    public function expire(int $holdId): bool
    {
        // transactional() commits when the function returns and rolls back if it throws.
        return $this->db->transactional(function () use ($holdId): bool {
            // Checking the status in the UPDATE itself means only one caller can win.
            $hold = $this->db->fetchAssociative(
                <<<'SQL'
                    UPDATE holds
                    SET status = 'expired'
                    WHERE id = :id
                        AND status = 'active'
                        AND expires_at <= :now
                    RETURNING order_id, distance_id;
                    SQL,
                ['id' => $holdId, 'now' => $this->clock->now()->format('Y-m-d\TH:i:s.uP')],
            );

            if (false === $hold) {
                return false;
            }

            $this->db->executeStatement(<<<'SQL'
                UPDATE orders
                SET status = 'expired'
                WHERE id = :id;
                SQL, ['id' => $hold['order_id']]);
            // Last, so the busy distance row is locked as briefly as possible.
            $this->spots->releaseSpot($hold['distance_id']);

            return true;
        });
    }

    /**
     * Expires every hold that is overdue when the call starts, oldest first, and returns
     * how many. One that fails is logged and left for the next call.
     *
     * @param ?\Closure(): bool $shouldStop asked before each hold; true ends the call early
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
     * Call outside a transaction: each hold is expired in its own.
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
}
