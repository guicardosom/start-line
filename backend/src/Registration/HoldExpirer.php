<?php

namespace App\Registration;

use App\Events\SpotCounter;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

final class HoldExpirer
{
    public function __construct(
        private readonly Connection $db,
        private readonly SpotCounter $spots,
        private readonly ClockInterface $clock,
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
