<?php

namespace App\Registration;

use App\Events\DistanceForHold;
use App\Events\EventCatalog;
use App\Events\SpotCounter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;

final class HoldService
{
    private const HOLD_LENGTH = '+10 minutes';

    public function __construct(
        private readonly Connection $db,
        private readonly EventCatalog $events,
        private readonly SpotCounter $spots,
        private readonly HoldExpirer $expirer,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * The order of the checks decides which answer wins; see "POST /holds" in docs/design.md.
     */
    public function startHold(int $accountId, int $distanceId): HoldResult
    {
        $distance = $this->events->distanceForHold($distanceId);
        if (null === $distance) {
            return new HoldResult(HoldOutcome::NotFound);
        }

        // Its own transaction, finished before the next one starts. In one transaction
        // we could lock two distance rows (release one, take another) and deadlock.
        $this->expirer->expireOverdueForAccount($accountId);

        // A second attempt is only needed if another request's hold blocked our
        // insert and was gone again by the time we looked for it.
        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            $existing = $this->activeHold($accountId);
            // A repeat of a successful request gets the same answer, even after closing.
            if (null !== $existing && $existing->distanceId === $distanceId) {
                return new HoldResult(HoldOutcome::Existing, $existing);
            }

            $now = $this->clock->now();
            if ($now < $distance->opensAt || $now >= $distance->closesAt) {
                return new HoldResult(HoldOutcome::RegistrationClosed);
            }

            if (null !== $existing) {
                return new HoldResult(HoldOutcome::HoldExists);
            }

            try {
                return $this->createHold($accountId, $distance, $now);
            } catch (UniqueConstraintViolationException $e) {
                // Another request for this account got there first. Anything else is a bug.
                if (!str_contains($e->getMessage(), 'one_active_hold_per_account')) {
                    throw $e;
                }
            }
        }

        return new HoldResult(HoldOutcome::HoldExists);
    }

    private function createHold(int $accountId, DistanceForHold $distance, \DateTimeImmutable $now): HoldResult
    {
        // Whole seconds, so this answer and a later repeat show exactly the same time.
        $expiresAt = $now->setTimestamp($now->getTimestamp())->modify(self::HOLD_LENGTH);

        $this->db->beginTransaction();
        try {
            $orderId = $this->db->fetchOne(
                "INSERT INTO orders (account_id, price_cents, status, created_at)
                 VALUES (:account, :price, 'open', :now) RETURNING id",
                ['account' => $accountId, 'price' => $distance->priceCents, 'now' => $now->format(\DATE_ATOM)],
            );
            $this->db->executeStatement(
                "INSERT INTO hold (order_id, account_id, distance_id, status, expires_at)
                 VALUES (:order, :account, :distance, 'active', :expires)",
                ['order' => $orderId, 'account' => $accountId, 'distance' => $distance->id, 'expires' => $expiresAt->format(\DATE_ATOM)],
            );

            // Last: every runner competes for the distance row, and it stays locked until commit.
            if (!$this->spots->takeSpot($distance->id)) {
                return new HoldResult(HoldOutcome::SoldOut);
            }
            $this->db->commit();
        } finally {
            // Still open means sold out or an exception. "finally" runs even after "return".
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
        }

        return new HoldResult(HoldOutcome::Created, new HoldView($orderId, $distance->id, $distance->priceCents, $expiresAt));
    }

    private function activeHold(int $accountId): ?HoldView
    {
        $row = $this->db->fetchAssociative(
            "SELECT h.order_id, h.distance_id, o.price_cents, h.expires_at
             FROM hold h JOIN orders o ON o.id = h.order_id
             WHERE h.account_id = :account AND h.status = 'active'",
            ['account' => $accountId],
        );

        if (false === $row) {
            return null;
        }

        return new HoldView(
            $row['order_id'],
            $row['distance_id'],
            $row['price_cents'],
            (new \DateTimeImmutable($row['expires_at']))->setTimezone(new \DateTimeZone('UTC')),
        );
    }
}
