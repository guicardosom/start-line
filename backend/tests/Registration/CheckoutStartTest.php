<?php

namespace App\Tests\Registration;

use App\Events\EventCatalog;
use App\Events\SpotCounter;
use App\Payments\PaymentStatus;
use App\Payments\PaymentStore;
use App\Registration\CheckoutOutcome;
use App\Registration\CheckoutResult;
use App\Registration\CheckoutService;
use App\Registration\HoldExpirer;
use App\Registration\HoldOutcome;
use App\Registration\HoldService;
use App\Registration\HoldView;
use App\Registration\ParticipantDetails;
use App\Registration\RegistrationFinisher;
use App\Registration\ReleaseOutcome;
use App\Shared\RequestIdSubscriber;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\FakePaymentProvider;
use App\Tests\Support\Fixtures;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class CheckoutStartTest extends DatabaseTestCase
{
    private const PRICE_CENTS = 4500;

    private Fixtures $fixtures;
    private MockClock $clock;
    private PaymentStore $payments;
    private HoldExpirer $expirer;
    private HoldService $holds;
    private CheckoutService $checkout;
    private int $eventId;
    private int $distanceId;
    private int $accountId;
    private HoldView $hold;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new Fixtures($this->db);
        $this->clock = new MockClock('2027-01-10T12:00:00+00:00');
        $this->payments = new PaymentStore($this->db, $this->clock, new RequestIdSubscriber());
        $spots = new SpotCounter($this->db);
        $this->expirer = new HoldExpirer($this->db, $spots, $this->clock, new NullLogger());
        $this->holds = new HoldService($this->db, new EventCatalog($this->db), $spots, $this->expirer, $this->payments, $this->clock);
        // These tests only start payments, so the provider and the finisher are never used.
        $this->checkout = new CheckoutService(
            $this->db,
            $this->payments,
            $this->expirer,
            $this->clock,
            new FakePaymentProvider(),
            static::getContainer()->get(RegistrationFinisher::class),
            new NullLogger(),
        );

        $this->eventId = $this->fixtures->event(['opens_at' => '2027-01-01T00:00:00+00:00', 'closes_at' => '2027-02-01T00:00:00+00:00']);
        $this->distanceId = $this->fixtures->distance($this->eventId, capacity: 5, priceCents: self::PRICE_CENTS);
        $this->accountId = $this->fixtures->account();
        $this->hold = $this->holds->startHold($this->accountId, $this->distanceId)->hold;
    }

    public function testStartsAPendingPaymentForTheLockedPrice(): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET price_cents = 9900;
            SQL);

        $result = $this->start();

        self::assertSame(CheckoutOutcome::Started, $result->outcome);
        self::assertSame(PaymentStatus::Pending, $result->payment->status);
        self::assertSame($this->hold->orderId, $result->payment->orderId);
        self::assertSame(self::PRICE_CENTS, $result->payment->amountCents);
        self::assertSame(1, $this->rowCount('payments'));
        self::assertSame(
            [['order_id' => $this->hold->orderId, 'distance_id' => $this->distanceId, 'normalized_name' => 'ana lima', 'birth_date' => '1990-05-17', 'status' => 'pending', 'confirmed_at' => null]],
            $this->db->fetchAllAssociative(<<<'SQL'
                SELECT
                    order_id,
                    distance_id,
                    normalized_name,
                    birth_date,
                    status,
                    confirmed_at
                FROM registrations;
                SQL),
        );
        $participant = $this->db->fetchAssociative(<<<'SQL'
            SELECT
                name,
                emergency_contact_name,
                emergency_contact_phone,
                waiver_accepted_at
            FROM participants;
            SQL);
        self::assertSame(['Ana Lima', 'Rui Lima', '555-0100'], \array_slice(array_values($participant), 0, 3));
        self::assertEquals($this->clock->now(), new \DateTimeImmutable($participant['waiver_accepted_at']));
        $this->assertHold('active', spotsTaken: 1);
    }

    public function testSameKeyReturnsTheSamePayment(): void
    {
        $first = $this->start();

        $repeat = $this->start();
        self::assertSame(CheckoutOutcome::Existing, $repeat->outcome);
        self::assertEquals($first->payment, $repeat->payment);

        $this->failPayment($first->payment->id);
        $repeat = $this->start();
        self::assertSame(CheckoutOutcome::Existing, $repeat->outcome);
        self::assertSame($first->payment->id, $repeat->payment->id);
        self::assertSame(PaymentStatus::Failed, $repeat->payment->status);
        self::assertSame(1, $this->rowCount('payments'));
        self::assertSame(0, $this->rowCount('registrations'));
    }

    public function testAnotherKeyWhilePendingReturnsTheFirst(): void
    {
        $first = $this->start();

        $second = $this->start('key-2', $this->participant('Someone Else'));

        self::assertSame(CheckoutOutcome::Existing, $second->outcome);
        self::assertEquals($first->payment, $second->payment);
        self::assertSame(1, $this->rowCount('payments'));
        self::assertSame(['Ana Lima'], $this->participantNames());
    }

    public function testRetryAfterFailureKeepsTheCorrectedName(): void
    {
        $this->failPayment($this->start(participant: $this->participant('Ana Lma'))->payment->id);

        $retry = $this->start('key-2', $this->participant('Ana Lima'));

        self::assertSame(CheckoutOutcome::Started, $retry->outcome);
        self::assertSame(2, $this->rowCount('payments'));
        self::assertSame(['Ana Lima'], $this->participantNames());
        self::assertSame(['ana lima'], $this->db->fetchFirstColumn(<<<'SQL'
            SELECT
                normalized_name
            FROM registrations;
            SQL));
    }

    public function testOverdueHoldIsRefusedAndExpired(): void
    {
        $this->clock->sleep(600);

        $this->assertRefused(CheckoutOutcome::HoldNotActive, $this->start());

        $this->assertHold('expired', spotsTaken: 0);
        $this->assertNothingStarted();
    }

    public function testReleasedHoldIsRefused(): void
    {
        $this->holds->release($this->accountId, $this->hold->holdId);

        $this->assertRefused(CheckoutOutcome::HoldNotActive, $this->start());

        $this->assertHold('released', spotsTaken: 0);
        $this->assertNothingStarted();
    }

    public function testAnotherRunnersOrderIsNotFound(): void
    {
        $other = $this->fixtures->account('other@example.com');

        $this->assertRefused(CheckoutOutcome::NotFound, $this->checkout->start($other, $this->hold->orderId, $this->participant(), 'key-1'));
        $this->assertRefused(CheckoutOutcome::NotFound, $this->checkout->start($this->accountId, 999, $this->participant(), 'key-1'));

        $this->assertNothingStarted();
    }

    public function testKeyFromAnotherOrderIsRefused(): void
    {
        $this->start();
        [$accountId, $hold] = $this->anotherRunner();

        $result = $this->checkout->start($accountId, $hold->orderId, $this->participant('Bo Diaz'), 'key-1');

        // No payment in the answer, so nothing about the other order gets out.
        $this->assertRefused(CheckoutOutcome::KeyReused, $result);
        self::assertSame(1, $this->rowCount('payments'));
        self::assertSame(['Ana Lima'], $this->participantNames());
    }

    public function testAlreadyRegisteredParticipantIsRefusedBeforePaying(): void
    {
        [$accountId, $hold] = $this->anotherRunner();
        $this->checkout->start($accountId, $hold->orderId, $this->participant('ANA  LIMA'), 'key-other');
        $this->db->executeStatement(<<<'SQL'
            UPDATE registrations
            SET status = 'confirmed';
            SQL);

        $this->assertRefused(CheckoutOutcome::AlreadyRegistered, $this->start());

        self::assertNull($this->payments->latestForOrder($this->hold->orderId));
        self::assertSame(['ANA  LIMA'], $this->participantNames());
    }

    public function testParticipantBeingPaidForElsewhereIsRefused(): void
    {
        [$accountId, $hold] = $this->anotherRunner();
        $this->checkout->start($accountId, $hold->orderId, $this->participant('ANA  LIMA'), 'key-other');

        $this->assertRefused(CheckoutOutcome::RegistrationInProgress, $this->start());

        self::assertNull($this->payments->latestForOrder($this->hold->orderId));
        self::assertSame(['ANA  LIMA'], $this->participantNames());
        self::assertSame(1, $this->rowCount('registrations'));
        $this->assertHold('active', spotsTaken: 2);
    }

    public function testSameParticipantInAnotherDistanceIsAllowed(): void
    {
        [$accountId, $hold] = $this->anotherRunner($this->fixtures->distance($this->eventId));
        $this->checkout->start($accountId, $hold->orderId, $this->participant(), 'key-other');

        self::assertSame(CheckoutOutcome::Started, $this->start()->outcome);
    }

    public function testReleaseIsRefusedWhileAPaymentIsPending(): void
    {
        $this->start();

        self::assertSame(ReleaseOutcome::PaymentPending, $this->holds->release($this->accountId, $this->hold->holdId));

        $this->assertHold('active', spotsTaken: 1);
    }

    public function testReleaseWorksAfterAFailedPayment(): void
    {
        $this->failPayment($this->start()->payment->id);

        self::assertSame(ReleaseOutcome::Released, $this->holds->release($this->accountId, $this->hold->holdId));

        $this->assertHold('released', spotsTaken: 0);
    }

    public function testOverdueHoldWithAPendingPaymentIsKept(): void
    {
        $this->start();
        $this->clock->sleep(600 + 60);

        self::assertFalse($this->expirer->expire($this->hold->holdId));
        self::assertSame(0, $this->expirer->expireOverdue());

        $this->assertHold('active', spotsTaken: 1);
        $this->clock->sleep(59);
        self::assertFalse($this->expirer->expire($this->hold->holdId));
    }

    public function testKeptHoldEndsAfterTwoMinutes(): void
    {
        $this->start();
        $this->clock->sleep(600 + 120);

        self::assertTrue($this->expirer->expire($this->hold->holdId));

        $this->assertHold('expired', spotsTaken: 0);
        self::assertSame(PaymentStatus::Pending, $this->payments->findByRequestKey('key-1')->status);
        self::assertSame('pending', $this->db->fetchOne(<<<'SQL'
            SELECT
                status
            FROM registrations;
            SQL));
    }

    /**
     * As long as the payment has no result, every repeat is answered with it, and never with
     * "hold not active": the runner may have been charged.
     */
    public function testPendingPaymentIsReturnedEvenAfterTheHoldHasEnded(): void
    {
        $payment = $this->start()->payment;

        // One minute overdue, so the hold is kept for the payment (D-25).
        $this->clock->sleep(600 + 60);
        foreach (['key-1', 'key-2'] as $key) {
            $repeat = $this->start($key);
            self::assertSame(CheckoutOutcome::Existing, $repeat->outcome, $key);
            self::assertEquals($payment, $repeat->payment, $key);
        }
        $this->assertHold('active', spotsTaken: 1);

        // Two minutes overdue: the hold ends, but the payment is still unanswered.
        $this->clock->sleep(60);
        self::assertTrue($this->expirer->expire($this->hold->holdId));
        foreach (['key-1', 'key-2'] as $key) {
            $repeat = $this->start($key);
            self::assertSame(CheckoutOutcome::Existing, $repeat->outcome, $key);
            self::assertEquals($payment, $repeat->payment, $key);
        }
        self::assertSame(1, $this->rowCount('payments'));
        $this->assertHold('expired', spotsTaken: 0);
    }

    public function testNoNewPaymentOnceTheTenMinutesAreOver(): void
    {
        $payment = $this->start()->payment;
        $this->clock->sleep(600 + 60);
        $this->failPayment($payment->id);

        $this->assertRefused(CheckoutOutcome::HoldNotActive, $this->start('key-2'));

        $this->assertHold('expired', spotsTaken: 0);
        self::assertSame(1, $this->rowCount('payments'));
    }

    public function testKeptHoldCannotBeReleasedOrReplaced(): void
    {
        $this->start();
        $this->clock->sleep(600 + 60);

        self::assertSame(ReleaseOutcome::PaymentPending, $this->holds->release($this->accountId, $this->hold->holdId));
        foreach ([$this->distanceId, $this->fixtures->distance($this->eventId)] as $distanceId) {
            $result = $this->holds->startHold($this->accountId, $distanceId);

            self::assertSame(HoldOutcome::HoldExists, $result->outcome);
            self::assertNull($result->hold);
        }

        $this->assertHold('active', spotsTaken: 1);
    }

    private function start(string $requestKey = 'key-1', ?ParticipantDetails $participant = null): CheckoutResult
    {
        return $this->checkout->start($this->accountId, $this->hold->orderId, $participant ?? $this->participant(), $requestKey);
    }

    private function participant(string $name = 'Ana Lima'): ParticipantDetails
    {
        return ParticipantDetails::fromArray([
            'participant' => [
                'name' => $name,
                'birthDate' => '1990-05-17',
                'emergencyContact' => ['name' => 'Rui Lima', 'phone' => '555-0100'],
            ],
            'waiverAccepted' => true,
        ]);
    }

    /**
     * @return array{int, HoldView} The account and its hold.
     */
    private function anotherRunner(?int $distanceId = null): array
    {
        $accountId = $this->fixtures->account('other@example.com');

        return [$accountId, $this->holds->startHold($accountId, $distanceId ?? $this->distanceId)->hold];
    }

    /**
     * What finishing a declined payment changes: a pending registration exists only while
     * its payment is pending (D-24).
     */
    private function failPayment(int $paymentId): void
    {
        $this->db->transactional(function () use ($paymentId): void {
            self::assertTrue($this->payments->markFailed($paymentId));
            $this->db->executeStatement(<<<'SQL'
                DELETE FROM registrations
                WHERE order_id = :order_id;
                SQL, ['order_id' => $this->hold->orderId]);
        });
    }

    private function assertRefused(CheckoutOutcome $expected, CheckoutResult $result): void
    {
        self::assertSame($expected, $result->outcome);
        self::assertNull($result->payment);
    }

    private function assertNothingStarted(): void
    {
        self::assertSame([0, 0, 0], [$this->rowCount('participants'), $this->rowCount('registrations'), $this->rowCount('payments')]);
    }

    private function assertHold(string $status, int $spotsTaken): void
    {
        self::assertSame($status, $this->db->fetchOne(<<<'SQL'
            SELECT
                status
            FROM holds
            WHERE id = :id;
            SQL, ['id' => $this->hold->holdId]));
        self::assertSame($spotsTaken, $this->db->fetchOne(<<<'SQL'
            SELECT
                spots_taken
            FROM distances
            WHERE id = :id;
            SQL, ['id' => $this->distanceId]));
    }

    private function rowCount(string $table): int
    {
        return $this->db->fetchOne('SELECT count(*) FROM '.$this->db->quoteSingleIdentifier($table));
    }

    /**
     * @return list<string>
     */
    private function participantNames(): array
    {
        return $this->db->fetchFirstColumn(<<<'SQL'
            SELECT
                name
            FROM participants;
            SQL);
    }
}
