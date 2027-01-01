<?php

namespace App\Tests\Registration;

use App\Events\EventCatalog;
use App\Events\SpotCounter;
use App\Payments\PaymentStore;
use App\Registration\HoldExpirer;
use App\Registration\HoldOutcome;
use App\Registration\HoldResult;
use App\Registration\HoldService;
use App\Registration\ReleaseOutcome;
use App\Shared\RequestIdSubscriber;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class HoldServiceTest extends DatabaseTestCase
{
    private const OPENS_AT = '2027-01-01T00:00:00+00:00';
    private const CLOSES_AT = '2027-02-01T00:00:00+00:00';

    private Fixtures $fixtures;
    // Like a fake TimeProvider: time only moves when the test says so.
    private MockClock $clock;
    private HoldExpirer $expirer;
    private HoldService $holds;
    private int $accountId;
    private int $eventId;
    private int $distanceId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new Fixtures($this->db);
        $this->clock = new MockClock('2027-01-10T12:00:00+00:00');
        $counter = new SpotCounter($this->db);
        $this->expirer = new HoldExpirer($this->db, $counter, $this->clock, new NullLogger());
        $this->holds = new HoldService($this->db, new EventCatalog($this->db), $counter, $this->expirer, new PaymentStore($this->db, $this->clock, new RequestIdSubscriber()), $this->clock);

        $this->accountId = $this->fixtures->account();
        $this->eventId = $this->fixtures->event(['opens_at' => self::OPENS_AT, 'closes_at' => self::CLOSES_AT]);
        $this->distanceId = $this->fixtures->distance($this->eventId, capacity: 5, priceCents: 4500);
    }

    public function testCreatesHoldForTenMinutes(): void
    {
        $result = $this->start();

        self::assertSame(HoldOutcome::Created, $result->outcome);
        self::assertSame($this->distanceId, $result->hold->distanceId);
        self::assertSame(4500, $result->hold->priceCents);
        self::assertSame($this->clock->now()->getTimestamp() + 600, $result->hold->expiresAt->getTimestamp());
        self::assertSame('open', $this->orderStatus($result->hold->orderId));
        self::assertSame(1, $this->spotsTaken($this->distanceId));
    }

    public function testLocksInThePrice(): void
    {
        $orderId = $this->start()->hold->orderId;

        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET price_cents = 9900
            WHERE id = :id;
            SQL, ['id' => $this->distanceId]);

        self::assertSame(4500, $this->db->fetchOne(<<<'SQL'
            SELECT
                price_cents
            FROM orders
            WHERE id = :id;
            SQL, ['id' => $orderId]));
        self::assertSame(4500, $this->start()->hold->priceCents);
    }

    public function testRepeatingReturnsTheSameHold(): void
    {
        $first = $this->start();
        $this->clock->sleep(60);
        $second = $this->start();

        self::assertSame(HoldOutcome::Existing, $second->outcome);
        self::assertEquals($first->hold, $second->hold);
        self::assertSame(1, $this->spotsTaken($this->distanceId));
    }

    public function testSecondDistanceIsRefused(): void
    {
        $other = $this->otherDistance();
        $this->start();
        $before = $this->holdRows();

        $result = $this->start($other);

        self::assertSame(HoldOutcome::HoldExists, $result->outcome);
        self::assertSame(0, $this->spotsTaken($other));
        self::assertSame(1, $this->spotsTaken($this->distanceId));
        self::assertSame($before, $this->holdRows());
    }

    public function testSoldOutLeavesNothingBehind(): void
    {
        $full = $this->otherDistance(capacity: 0);

        $result = $this->start($full);

        self::assertSame(HoldOutcome::SoldOut, $result->outcome);
        self::assertNull($result->hold);
        $this->assertNoRows();
    }

    public function testUnknownOrDraftDistance(): void
    {
        $draft = $this->fixtures->distance($this->fixtures->event(['status' => 'draft']));

        self::assertSame(HoldOutcome::NotFound, $this->start($draft)->outcome);
        self::assertSame(HoldOutcome::NotFound, $this->start($draft + 1)->outcome);
        $this->assertNoRows();
    }

    public function testRegistrationWindowEdges(): void
    {
        $this->clock->modify('2026-12-31T23:59:59+00:00');
        self::assertSame(HoldOutcome::RegistrationClosed, $this->start()->outcome);

        $this->clock->modify(self::CLOSES_AT);
        self::assertSame(HoldOutcome::RegistrationClosed, $this->start()->outcome);
        $this->assertNoRows();

        $this->clock->modify(self::OPENS_AT);
        self::assertSame(HoldOutcome::Created, $this->start()->outcome);
    }

    public function testRepeatingAfterRegistrationClosesReturnsTheSameHold(): void
    {
        $this->clock->modify('2027-01-31T23:55:00+00:00');
        $first = $this->start();

        $this->clock->modify(self::CLOSES_AT);
        $second = $this->start();

        self::assertSame(HoldOutcome::Existing, $second->outcome);
        self::assertSame($first->hold->orderId, $second->hold->orderId);
        self::assertSame(1, $this->spotsTaken($this->distanceId));
    }

    public function testAnotherDistanceAfterRegistrationClosesIsRefusedAsClosed(): void
    {
        $other = $this->otherDistance();
        $this->clock->modify('2027-01-31T23:55:00+00:00');
        $this->start();
        $before = $this->holdRows();

        $this->clock->modify(self::CLOSES_AT);

        self::assertSame(HoldOutcome::RegistrationClosed, $this->start($other)->outcome);
        self::assertSame(0, $this->spotsTaken($other));
        self::assertSame($before, $this->holdRows());
    }

    public function testHoldElsewhereWinsOverSoldOut(): void
    {
        $full = $this->otherDistance(capacity: 0);
        $this->start();

        self::assertSame(HoldOutcome::HoldExists, $this->start($full)->outcome);
    }

    public function testOverdueHoldDoesNotBlockANewOne(): void
    {
        $first = $this->start();
        $this->clock->sleep(600);

        $second = $this->start();

        self::assertSame(HoldOutcome::Created, $second->outcome);
        self::assertNotSame($first->hold->orderId, $second->hold->orderId);
        self::assertSame(1, $this->spotsTaken($this->distanceId));
        self::assertSame('expired', $this->orderStatus($first->hold->orderId));
    }

    public function testOverdueHoldIsNotReturnedAfterRegistrationCloses(): void
    {
        $this->clock->modify('2027-01-31T23:55:00+00:00');
        $first = $this->start();
        $this->clock->sleep(600);

        $result = $this->start();

        self::assertSame(HoldOutcome::RegistrationClosed, $result->outcome);
        self::assertNull($result->hold);
        self::assertSame(0, $this->spotsTaken($this->distanceId));
        self::assertSame('expired', $this->orderStatus($first->hold->orderId));
    }

    public function testExpiringTwiceReleasesOnce(): void
    {
        $this->start();
        $this->holds->startHold($this->fixtures->account('other@example.com'), $this->distanceId);
        $holdId = $this->db->fetchOne(<<<'SQL'
            SELECT
                id
            FROM holds
            WHERE account_id = :account_id;
            SQL, ['account_id' => $this->accountId]);
        $this->clock->sleep(600);

        self::assertTrue($this->expirer->expire($holdId));
        self::assertFalse($this->expirer->expire($holdId));
        self::assertSame(1, $this->spotsTaken($this->distanceId));
    }

    public function testHoldIsNotExpiredBeforeItsTime(): void
    {
        $this->start();
        $holdId = $this->db->fetchOne(<<<'SQL'
            SELECT
                id
            FROM holds;
            SQL);
        $this->clock->sleep(599);

        self::assertFalse($this->expirer->expire($holdId));
        self::assertSame(1, $this->spotsTaken($this->distanceId));
    }

    public function testHoldCannotBeReleasedFromTheMomentItExpires(): void
    {
        $holdId = $this->start()->hold->holdId;
        $this->clock->sleep(600);

        self::assertSame(ReleaseOutcome::NotActive, $this->holds->release($this->accountId, $holdId));
        self::assertSame('expired', $this->db->fetchOne(<<<'SQL'
            SELECT
                status
            FROM holds;
            SQL));
        self::assertSame(0, $this->spotsTaken($this->distanceId));
    }

    public function testReleasedHoldIsNotExpiredLater(): void
    {
        $holdId = $this->start()->hold->holdId;
        $this->holds->startHold($this->fixtures->account('other@example.com'), $this->distanceId);
        $this->clock->sleep(599);

        self::assertSame(ReleaseOutcome::Released, $this->holds->release($this->accountId, $holdId));
        $this->clock->sleep(1);

        self::assertFalse($this->expirer->expire($holdId));
        self::assertSame(1, $this->spotsTaken($this->distanceId));
    }

    public function testConflictingHoldThatVanishesIsRetried(): void
    {
        // The database reports a conflict, but by the time the service looks, the
        // other hold is gone. A trigger fakes that on the first insert only.
        $this->withFakeConflicts(1, function (): void {
            $result = $this->start();

            self::assertSame(HoldOutcome::Created, $result->outcome);
            self::assertSame(1, $this->spotsTaken($this->distanceId));
        });
    }

    public function testConflictingHoldThatKeepsVanishingGivesHoldExists(): void
    {
        $this->withFakeConflicts(1000, function (): void {
            $result = $this->start();

            self::assertSame(HoldOutcome::HoldExists, $result->outcome);
            self::assertNull($result->hold);
            $this->assertNoRows();
        });
    }

    private function withFakeConflicts(int $times, \Closure $test): void
    {
        // A sequence keeps counting even when the transaction rolls back.
        $this->db->executeStatement('CREATE SEQUENCE fake_conflicts');
        $this->db->executeStatement(sprintf(<<<'SQL'
            CREATE FUNCTION fake_conflict() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                IF nextval('fake_conflicts') <= %d THEN
                RAISE unique_violation USING CONSTRAINT = 'uq_holds_account_id',
                MESSAGE = 'duplicate key value violates unique constraint "uq_holds_account_id"';
                END IF;
                RETURN NEW;
                END $$
            SQL, $times));
        $this->db->executeStatement('CREATE TRIGGER fake_conflict BEFORE INSERT ON holds FOR EACH ROW EXECUTE FUNCTION fake_conflict()');

        try {
            $test();
        } finally {
            $this->db->executeStatement('DROP TRIGGER fake_conflict ON holds');
            $this->db->executeStatement('DROP FUNCTION fake_conflict()');
            $this->db->executeStatement('DROP SEQUENCE fake_conflicts');
        }
    }

    private function start(?int $distanceId = null): HoldResult
    {
        return $this->holds->startHold($this->accountId, $distanceId ?? $this->distanceId);
    }

    private function otherDistance(int $capacity = 5): int
    {
        return $this->fixtures->distance($this->eventId, capacity: $capacity);
    }

    private function spotsTaken(int $distanceId): int
    {
        return $this->db->fetchOne(<<<'SQL'
            SELECT
                spots_taken
            FROM distances
            WHERE id = :id;
            SQL, ['id' => $distanceId]);
    }

    private function orderStatus(int $orderId): string
    {
        return $this->db->fetchOne(<<<'SQL'
            SELECT
                status
            FROM orders
            WHERE id = :id;
            SQL, ['id' => $orderId]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function holdRows(): array
    {
        return $this->db->fetchAllAssociative(<<<'SQL'
            SELECT
                *
            FROM holds
            ORDER BY id;
            SQL);
    }

    private function assertNoRows(): void
    {
        self::assertSame(0, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM orders;
            SQL));
        self::assertSame(0, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM holds;
            SQL));
    }
}
