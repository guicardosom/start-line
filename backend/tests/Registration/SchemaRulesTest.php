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
        $orderId = $this->fixtures->order($buyerId);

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

        $this->fixtures->order($accountId, -1);
    }

    public function testOrderCannotHaveTwoLivePayments(): void
    {
        $accountId = $this->fixtures->account();

        foreach (['pending', 'paid'] as $first) {
            foreach (['pending', 'paid'] as $second) {
                $orderId = $this->fixtures->order($accountId);
                $this->insertPayment($orderId, $first);

                try {
                    $this->insertPayment($orderId, $second);
                    self::fail(sprintf('A %s payment was added to a %s one.', $second, $first));
                } catch (UniqueConstraintViolationException $e) {
                    self::assertStringContainsString('uq_payments_order_id', $e->getMessage());
                }
            }
        }
    }

    public function testOrderCanBePaidAgainAfterAFailure(): void
    {
        $orderId = $this->fixtures->order($this->fixtures->account());

        $this->insertPayment($orderId, 'failed');
        $this->insertPayment($orderId, 'pending');

        self::assertSame(2, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM payments
            WHERE order_id = :order_id;
            SQL, ['order_id' => $orderId]));
    }

    public function testParticipantCannotHaveTwoLiveRegistrationsInADistance(): void
    {
        $accountId = $this->fixtures->account();
        $eventId = $this->fixtures->event();

        foreach (['pending', 'confirmed'] as $first) {
            foreach (['pending', 'confirmed'] as $second) {
                // The same person on two orders, so only their identity links the two.
                $distanceId = $this->fixtures->distance($eventId);
                $this->insertRegistration($accountId, $distanceId, $first);

                try {
                    $this->insertRegistration($accountId, $distanceId, $second);
                    self::fail(sprintf('A %s registration was added to a %s one.', $second, $first));
                } catch (UniqueConstraintViolationException $e) {
                    self::assertStringContainsString('uq_registrations_distance_id_participant', $e->getMessage());
                }
            }
        }
    }

    public function testParticipantCanRegisterAgainAfterCancellation(): void
    {
        $accountId = $this->fixtures->account();
        $distanceId = $this->fixtures->distance($this->fixtures->event());

        $this->insertRegistration($accountId, $distanceId, 'cancelled');
        $this->insertRegistration($accountId, $distanceId, 'confirmed');

        self::assertSame(2, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM registrations
            WHERE distance_id = :distance_id;
            SQL, ['distance_id' => $distanceId]));
    }

    public function testRegistrationIdentityMustMatchTheParticipant(): void
    {
        $accountId = $this->fixtures->account();
        $distanceId = $this->fixtures->distance($this->fixtures->event());

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('fk_registrations_participant_identity');

        // The participant was born on 1990-05-17.
        $this->insertRegistration($accountId, $distanceId, 'pending', birthDate: '1990-05-18');
    }

    public function testRegistrationMustBelongToTheSameOrderAsItsParticipant(): void
    {
        $accountId = $this->fixtures->account();
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $participantId = $this->fixtures->participant($this->fixtures->order($accountId));
        $otherOrderId = $this->fixtures->order($accountId);

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('fk_registrations_participant_id_order_id');

        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO registrations (order_id, participant_id, distance_id, normalized_name, birth_date, status, created_at)
                VALUES (:order_id, :participant_id, :distance_id, 'ana lima', '1990-05-17', 'pending', now());
                SQL,
            ['order_id' => $otherOrderId, 'participant_id' => $participantId, 'distance_id' => $distanceId],
        );
    }

    public function testPaymentHasAtMostOneRefund(): void
    {
        $paymentId = $this->insertPayment($this->fixtures->order($this->fixtures->account()), 'paid');
        $this->insertRefund($paymentId);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('uq_refunds_payment_id');

        $this->insertRefund($paymentId);
    }

    private function insertPayment(int $orderId, string $status): int
    {
        return $this->db->fetchOne(
            <<<'SQL'
                INSERT INTO payments (order_id, request_key, amount_cents, status, created_at, next_check_at)
                VALUES (:order_id, :request_key, 5000, :status, now(), now())
                RETURNING id;
                SQL,
            ['order_id' => $orderId, 'request_key' => bin2hex(random_bytes(8)), 'status' => $status],
        );
    }

    /**
     * Registers the fixtures' default participant, on a new order.
     *
     * @param string $birthDate The registration's copy, not the participant's.
     */
    private function insertRegistration(int $accountId, int $distanceId, string $status, string $birthDate = '1990-05-17'): void
    {
        $orderId = $this->fixtures->order($accountId);
        $participantId = $this->fixtures->participant($orderId);

        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO registrations (order_id, participant_id, distance_id, normalized_name, birth_date, status, created_at)
                VALUES (:order_id, :participant_id, :distance_id, 'ana lima', :birth_date, :status, now());
                SQL,
            [
                'order_id' => $orderId,
                'participant_id' => $participantId,
                'distance_id' => $distanceId,
                'birth_date' => $birthDate,
                'status' => $status,
            ],
        );
    }

    private function insertRefund(int $paymentId): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO refunds (payment_id, request_key, amount_cents, status, created_at, next_attempt_at)
                VALUES (:payment_id, :request_key, 5000, 'pending', now(), now());
                SQL,
            ['payment_id' => $paymentId, 'request_key' => bin2hex(random_bytes(8))],
        );
    }

    private function insertHold(int $accountId, int $distanceId, string $status): void
    {
        $orderId = $this->fixtures->order($accountId);

        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO holds (order_id, account_id, distance_id, status, expires_at)
                VALUES (:order_id, :account_id, :distance_id, :status, now() + interval '10 minutes');
                SQL,
            ['order_id' => $orderId, 'account_id' => $accountId, 'distance_id' => $distanceId, 'status' => $status],
        );
    }
}
