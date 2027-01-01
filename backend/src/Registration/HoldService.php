<?php

namespace App\Registration;

use App\Events\DistanceForHold;
use App\Events\EventCatalog;
use App\Events\SpotCounter;
use App\Payments\PaymentStatus;
use App\Payments\PaymentStore;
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
        private readonly PaymentStore $payments,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Holds a spot for 10 minutes, after expiring the account's overdue holds (RUN-2, RUN-3,
     * SYS-2, SYS-5).
     *
     * The order of the checks decides which answer wins: see "POST /holds" in docs/design.md.
     *
     * Concurrency: Call outside a transaction. A repeat returns the same hold while it lasts.
     * The unique index uq_holds_account_id allows one active hold per account.
     *
     * Security: $accountId must come from the session, never from the request.
     *
     * @see \App\Tests\Registration\HoldConcurrencyTest::testSameRunnerInParallelGetsOneHold()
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
            // registration closes (SYS-5). An overdue hold that is kept for its payment (D-25)
            // isn't returned, because no new payment can start on it.
            $now = $this->clock->now();
            if (null !== $existing && $existing->distanceId === $distanceId && $now < $existing->expiresAt) {
                return new HoldResult(HoldOutcome::Existing, $existing);
            }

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
     * Gives up the account's own active hold and returns its spot at once (RUN-9, D-16).
     *
     * An overdue hold is expired instead. A hold with a pending payment is left alone, because
     * the runner may already have been charged.
     *
     * Concurrency: Call outside a transaction. Only one of several releases, or an expiry, can
     * win. A release and the start of a payment can't both succeed.
     *
     * @see \App\Tests\Registration\HoldConcurrencyTest::testParallelReleasesReturnTheSpotOnce()
     * @see \App\Tests\Registration\HoldConcurrencyTest::testReleaseRacingExpiryReturnsTheSpotOnce()
     * @see \App\Tests\Registration\HoldConcurrencyTest::testReleaseRacingAPaymentStartNeverDoesBoth()
     */
    public function release(int $accountId, int $holdId): ReleaseOutcome
    {
        $this->db->beginTransaction();
        try {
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

            if (false !== $hold) {
                // After the UPDATE, which waits for a payment that is being started. A query
                // made before it would miss that payment.
                if (PaymentStatus::Pending === $this->payments->latestForOrder($hold['order_id'])?->status) {
                    return ReleaseOutcome::PaymentPending;
                }

                $this->db->executeStatement(<<<'SQL'
                    UPDATE orders
                    SET status = 'released'
                    WHERE id = :id;
                    SQL, ['id' => $hold['order_id']]);
                // Last, so the busy distance row is locked as briefly as possible.
                $this->spots->releaseSpot($hold['distance_id']);
                $this->db->commit();

                return ReleaseOutcome::Released;
            }
        } finally {
            // Still open means nothing to release, a pending payment or an exception.
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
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

        // Still active after that means it was kept for its pending payment (D-25).
        $status = $this->db->fetchOne(
            <<<'SQL'
                SELECT
                    status
                FROM holds
                WHERE id = :id;
                SQL,
            ['id' => $holdId],
        );

        return 'active' === $status ? ReleaseOutcome::PaymentPending : ReleaseOutcome::NotActive;
    }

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
