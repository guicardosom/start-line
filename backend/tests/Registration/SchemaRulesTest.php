<?php

namespace App\Tests\Registration;

use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Purpose: Tests that the database itself refuses data that must never exist (NFR-1, SYS-2).
 *
 * These bypass the application on purpose: the database alone must refuse.
 */
final class SchemaRulesTest extends DatabaseTestCase
{
    private Fixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new Fixtures($this->db);
    }

    public function testSpotsTakenCannotExceedCapacity(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());

        // DriverException is the parent of every database error, so the
        // constraint name is what proves the right rule refused.
        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('ck_distances_spots_within_capacity');

        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET spots_taken = capacity + 1
            WHERE id = :id;
            SQL, ['id' => $distanceId]);
    }

    public function testSpotsTakenCannotGoBelowZero(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('ck_distances_spots_within_capacity');

        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET spots_taken = -1
            WHERE id = :id;
            SQL, ['id' => $distanceId]);
    }

    public function testAccountCannotHaveTwoActiveHolds(): void
    {
        $accountId = $this->fixtures->account();
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $this->insertHold($accountId, $distanceId, 'active');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('uq_holds_account_id');

        $this->insertHold($accountId, $distanceId, 'active');
    }

    public function testAccountCanHoldAgainAfterExpiry(): void
    {
        $accountId = $this->fixtures->account();
        $distanceId = $this->fixtures->distance($this->fixtures->event());

        $this->insertHold($accountId, $distanceId, 'expired');
        $this->insertHold($accountId, $distanceId, 'active');

        self::assertSame(2, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM holds
            WHERE account_id = :account_id;
            SQL, ['account_id' => $accountId]));
    }

    public function testEmailIsUniqueIgnoringCase(): void
    {
        $this->fixtures->account('ana@example.com');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('uq_accounts_email');

        $this->fixtures->account('Ana@Example.com');
    }

    public function testHoldMustBelongToTheSameAccountAsItsOrder(): void
    {
        $buyerId = $this->fixtures->account('buyer@example.com');
        $otherId = $this->fixtures->account('other@example.com');
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $orderId = $this->insertOrder($buyerId, 5000);

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('fk_holds_order_id_account_id');

        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO holds (order_id, account_id, distance_id, status, expires_at)
                VALUES (:order_id, :account_id, :distance_id, 'active', now() + interval '10 minutes');
                SQL,
            ['order_id' => $orderId, 'account_id' => $otherId, 'distance_id' => $distanceId],
        );
    }

    public function testOrderPriceCannotBeNegative(): void
    {
        $accountId = $this->fixtures->account();

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('ck_orders_price_not_negative');

        $this->insertOrder($accountId, -1);
    }

    private function insertOrder(int $accountId, int $priceCents): int
    {
        return $this->db->fetchOne(
            <<<'SQL'
                INSERT INTO orders (account_id, price_cents, status, created_at)
                VALUES (:account_id, :price_cents, 'open', now())
                RETURNING id;
                SQL,
            ['account_id' => $accountId, 'price_cents' => $priceCents],
        );
    }

    private function insertHold(int $accountId, int $distanceId, string $status): void
    {
        $orderId = $this->insertOrder($accountId, 5000);

        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO holds (order_id, account_id, distance_id, status, expires_at)
                VALUES (:order_id, :account_id, :distance_id, :status, now() + interval '10 minutes');
                SQL,
            ['order_id' => $orderId, 'account_id' => $accountId, 'distance_id' => $distanceId, 'status' => $status],
        );
    }
}
