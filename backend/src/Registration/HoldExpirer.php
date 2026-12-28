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
                "UPDATE hold SET status = 'expired'
                 WHERE id = :id AND status = 'active' AND expires_at <= :now
                 RETURNING order_id, distance_id",
                ['id' => $holdId, 'now' => $this->clock->now()->format('Y-m-d\TH:i:s.uP')],
            );

            if (false === $hold) {
                return false;
            }

            $this->db->executeStatement("UPDATE orders SET status = 'expired' WHERE id = :id", ['id' => $hold['order_id']]);
            // Last, so the busy distance row is locked as briefly as possible.
            $this->spots->releaseSpot($hold['distance_id']);

            return true;
        });
    }

    /**
     * Expires overdue holds, oldest first, and returns how many. One that fails is
     * logged and left for the next call.
     */
    public function expireOverdue(int $limit = 500): int
    {
        $holdIds = $this->db->fetchFirstColumn(
            "SELECT id FROM hold WHERE status = 'active' AND expires_at <= :now ORDER BY expires_at LIMIT :limit",
            ['now' => $this->clock->now()->format('Y-m-d\TH:i:s.uP'), 'limit' => $limit],
            ['limit' => ParameterType::INTEGER],
        );

        $expired = 0;
        foreach ($holdIds as $holdId) {
            try {
                if ($this->expire($holdId)) {
                    ++$expired;
                }
            } catch (\Throwable $e) {
                $this->logger->error('Could not expire a hold', ['hold_id' => $holdId, 'exception' => $e]);
            }
        }

        return $expired;
    }

    /**
     * Call outside a transaction: each hold is expired in its own.
     */
    public function expireOverdueForAccount(int $accountId): void
    {
        $holdIds = $this->db->fetchFirstColumn(
            "SELECT id FROM hold WHERE account_id = :account AND status = 'active' AND expires_at <= :now",
            ['account' => $accountId, 'now' => $this->clock->now()->format('Y-m-d\TH:i:s.uP')],
        );

        foreach ($holdIds as $holdId) {
            $this->expire($holdId);
        }
    }
}
