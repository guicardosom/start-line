<?php

namespace App\Tests\Registration;

use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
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
        $this->expectExceptionMessage('spots_within_capacity');

        $this->db->executeStatement('UPDATE distance SET spots_taken = capacity + 1 WHERE id = ?', [$distanceId]);
    }

    public function testSpotsTakenCannotGoBelowZero(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('spots_within_capacity');

        $this->db->executeStatement('UPDATE distance SET spots_taken = -1 WHERE id = ?', [$distanceId]);
    }

    public function testAccountCannotHaveTwoActiveHolds(): void
    {
        $accountId = $this->fixtures->account();
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $this->insertHold($accountId, $distanceId, 'active');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('one_active_hold_per_account');

        $this->insertHold($accountId, $distanceId, 'active');
    }

    public function testAccountCanHoldAgainAfterExpiry(): void
    {
        $accountId = $this->fixtures->account();
        $distanceId = $this->fixtures->distance($this->fixtures->event());

        $this->insertHold($accountId, $distanceId, 'expired');
        $this->insertHold($accountId, $distanceId, 'active');

        self::assertSame(2, $this->db->fetchOne('SELECT count(*) FROM hold WHERE account_id = ?', [$accountId]));
    }

    public function testEmailIsUniqueIgnoringCase(): void
    {
        $this->fixtures->account('ana@example.com');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('account_email_unique');

        $this->fixtures->account('Ana@Example.com');
    }

    public function testHoldMustBelongToTheSameAccountAsItsOrder(): void
    {
        $buyerId = $this->fixtures->account('buyer@example.com');
        $otherId = $this->fixtures->account('other@example.com');
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $orderId = $this->insertOrder($buyerId, 5000);

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('hold_account_matches_order');

        $this->db->executeStatement(
            "INSERT INTO hold (order_id, account_id, distance_id, status, expires_at) VALUES (?, ?, ?, 'active', now() + interval '10 minutes')",
            [$orderId, $otherId, $distanceId],
        );
    }

    public function testOrderPriceCannotBeNegative(): void
    {
        $accountId = $this->fixtures->account();

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('orders_price_not_negative');

        $this->insertOrder($accountId, -1);
    }

    private function insertOrder(int $accountId, int $priceCents): int
    {
        return $this->db->fetchOne(
            "INSERT INTO orders (account_id, price_cents, status, created_at) VALUES (?, ?, 'open', now()) RETURNING id",
            [$accountId, $priceCents],
        );
    }

    private function insertHold(int $accountId, int $distanceId, string $status): void
    {
        $orderId = $this->insertOrder($accountId, 5000);

        $this->db->executeStatement(
            "INSERT INTO hold (order_id, account_id, distance_id, status, expires_at) VALUES (?, ?, ?, ?, now() + interval '10 minutes')",
            [$orderId, $accountId, $distanceId, $status],
        );
    }
}
