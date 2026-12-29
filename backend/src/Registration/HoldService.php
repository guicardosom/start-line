<?php

namespace App\Registration;

use App\Events\DistanceForHold;
use App\Events\EventCatalog;
use App\Events\SpotCounter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;

/**
 * Purpose: Starts and releases holds, the rules for both.
 * Implements: SYS-2, SYS-3, D-5
 */
final class HoldService
{
    private const HOLD_LENGTH = '+10 minutes';

    /**
     * Purpose: Receive the connection, event reader, spot counter, expirer and clock.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly EventCatalog $events,
        private readonly SpotCounter $spots,
        private readonly HoldExpirer $expirer,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Purpose: Hold a spot for 10 minutes. The order of the checks decides which answer wins;
     * see "POST /holds" in docs/design.md.
     * Changes: Adds an order and a hold and takes one spot. First expires the account's
     * overdue holds.
     * Concurrency: A repeat returns the same hold while it lasts. A unique index allows one
     * active hold per account, even for parallel requests.
     * Requires: Call outside a transaction.
     * Implements: RUN-2, RUN-3, SYS-2, SYS-5
     *
     * @param int $accountId  The runner's account, taken from the session.
     * @param int $distanceId The distance wanted.
     *
     * @return HoldResult Created or Existing with the hold, otherwise SoldOut,
     *                    RegistrationClosed, HoldExists or NotFound.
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
            // A repeat of a successful request gets the same hold while it lasts, even after
            // registration closes (SYS-5).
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
                // Another request for this account got there first. A violation of any other unique
                // index is a bug.
                if (!str_contains($e->getMessage(), 'uq_holds_account_id')) {
                    throw $e;
                }
            }
        }

        return new HoldResult(HoldOutcome::HoldExists);
    }

    /**
     * Purpose: Give up the account's own active hold and return its spot at once.
     * Changes: Marks the hold and its order released and releases the spot. An overdue hold is
     * expired instead.
     * Concurrency: One transaction. Only one of several releases or an expiry can win.
     * Requires: Call outside a transaction.
     * Implements: RUN-9, D-16
     *
     * @param int $accountId The account asking.
     * @param int $holdId    The hold to release.
     *
     * @return ReleaseOutcome Released; NotActive if the account's hold already ended or is
     *                        overdue; NotFound if the account has no such hold.
     */
    public function release(int $accountId, int $holdId): ReleaseOutcome
    {
        $released = $this->db->transactional(function () use ($accountId, $holdId): bool {
            // Owner, status and time are checked by the UPDATE itself, so a second
            // release or the expiry of the same hold can't also win.
            $hold = $this->db->fetchAssociative(
                <<<'SQL'
                    UPDATE holds
                    SET status = 'released'
                    WHERE id = :id
                        AND account_id = :account
                        AND status = 'active'
                        AND expires_at > :now
                    RETURNING order_id, distance_id;
                    SQL,
                ['id' => $holdId, 'account' => $accountId, 'now' => $this->clock->now()->format('Y-m-d\TH:i:s.uP')],
            );

            if (false === $hold) {
                return false;
            }

            $this->db->executeStatement(<<<'SQL'
                UPDATE orders
                SET status = 'released'
                WHERE id = :id;
                SQL, ['id' => $hold['order_id']]);
            // Last, so the busy distance row is locked as briefly as possible.
            $this->spots->releaseSpot($hold['distance_id']);

            return true;
        });

        if ($released) {
            return ReleaseOutcome::Released;
        }

        $owned = $this->db->fetchOne(
            <<<'SQL'
                SELECT
                    1
                FROM holds
                WHERE id = :id
                    AND account_id = :account;
                SQL,
            ['id' => $holdId, 'account' => $accountId],
        );
        if (false === $owned) {
            return ReleaseOutcome::NotFound;
        }

        // An overdue hold the worker hasn't reached yet is expired now, so its spot
        // returns. For any other hold this changes nothing.
        $this->expirer->expire($holdId);

        return ReleaseOutcome::NotActive;
    }

    /**
     * Purpose: Write the order and hold and take the spot, in one transaction. Nothing is kept
     * if the distance is sold out.
     */
    private function createHold(int $accountId, DistanceForHold $distance, \DateTimeImmutable $now): HoldResult
    {
        // Whole seconds, so this answer and a later repeat show exactly the same time.
        $expiresAt = $now->setTimestamp($now->getTimestamp())->modify(self::HOLD_LENGTH);

        $this->db->beginTransaction();
        try {
            $orderId = $this->db->fetchOne(
                <<<'SQL'
                    INSERT INTO orders (account_id, price_cents, status, created_at)
                    VALUES (:account, :price, 'open', :now)
                    RETURNING id;
                    SQL,
                ['account' => $accountId, 'price' => $distance->priceCents, 'now' => $now->format(\DATE_ATOM)],
            );
            $holdId = $this->db->fetchOne(
                <<<'SQL'
                    INSERT INTO holds (order_id, account_id, distance_id, status, expires_at)
                    VALUES (:order, :account, :distance, 'active', :expires)
                    RETURNING id;
                    SQL,
                ['order' => $orderId, 'account' => $accountId, 'distance' => $distance->id, 'expires' => $expiresAt->format(\DATE_ATOM)],
            );

            // Last: every runner competes for the distance row, and it stays locked until commit.
            if (!$this->spots->takeSpot($distance->id)) {
                return new HoldResult(HoldOutcome::SoldOut);
            }
            $this->db->commit();
        } finally {
            // Still open means sold out or an exception.
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
        }

        return new HoldResult(HoldOutcome::Created, new HoldView($holdId, $orderId, $distance->id, $distance->priceCents, $expiresAt));
    }

    /**
     * @return HoldView|null The account's active hold, overdue or not.
     */
    private function activeHold(int $accountId): ?HoldView
    {
        $row = $this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    h.id,
                    h.order_id,
                    h.distance_id,
                    o.price_cents,
                    h.expires_at
                FROM holds AS h
                INNER JOIN orders AS o
                    ON o.id = h.order_id
                WHERE h.account_id = :account
                    AND h.status = 'active';
                SQL,
            ['account' => $accountId],
        );

        if (false === $row) {
            return null;
        }

        return new HoldView(
            $row['id'],
            $row['order_id'],
            $row['distance_id'],
            $row['price_cents'],
            (new \DateTimeImmutable($row['expires_at']))->setTimezone(new \DateTimeZone('UTC')),
        );
    }
}
