<?php

namespace App\Tests\Registration;

use App\Accounts\AccountRepository;
use App\Events\EventCatalog;
use App\Events\SpotCounter;
use App\Notifications\Outbox;
use App\Payments\Payment;
use App\Payments\PaymentStore;
use App\Payments\ProviderResult;
use App\Payments\RefundService;
use App\Registration\CheckoutOutcome;
use App\Registration\CheckoutResult;
use App\Registration\CheckoutService;
use App\Registration\CounterCheck;
use App\Registration\FinishOutcome;
use App\Registration\HoldExpirer;
use App\Registration\HoldService;
use App\Registration\HoldView;
use App\Registration\ParticipantDetails;
use App\Registration\PaymentCheckCommand;
use App\Registration\RegistrationFinisher;
use App\Shared\RequestIdSubscriber;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\FakePaymentProvider;
use App\Tests\Support\Fixtures;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

final class RegistrationFinisherTest extends DatabaseTestCase
{
    private const PRICE_CENTS = 4505;

    private Fixtures $fixtures;
    private MockClock $clock;
    private PaymentStore $payments;
    private HoldExpirer $expirer;
    private HoldService $holds;
    private CheckoutService $checkout;
    private RegistrationFinisher $finisher;
    private TestHandler $log;
    private int $eventId;
    private int $distanceId;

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
        $this->log = new TestHandler();
        $this->finisher = $this->finisherOn($this->db);

        $this->eventId = $this->fixtures->event([
            'opens_at' => '2027-01-01T00:00:00+00:00',
            'closes_at' => '2027-02-01T00:00:00+00:00',
            'event_date' => '2027-06-12',
        ]);
        $this->distanceId = $this->fixtures->distance($this->eventId, capacity: 1, priceCents: self::PRICE_CENTS);
    }

    public function testPaidInTimeConfirms(): void
    {
        [$hold, $payment] = $this->pay('ana@example.com', 'Ana Lima');
        $this->clock->sleep(60);

        self::assertSame(FinishOutcome::Confirmed, $this->finisher->finish($payment, ProviderResult::Charged));

        $this->assertState($hold, $payment, ['paid', 'used', 'completed', 'confirmed']);
        self::assertEquals($this->clock->now(), new \DateTimeImmutable($this->db->fetchOne(<<<'SQL'
            SELECT
                confirmed_at
            FROM registrations;
            SQL)));
        self::assertSame(1, $this->spotsTaken());
        self::assertSame(0, $this->rowCount('refunds'));
        $this->assertOneEmail('ana@example.com', 'You are registered for City Run');
    }

    #[TestWith([ProviderResult::Declined])]
    #[TestWith([ProviderResult::NeverCharged])]
    public function testDeclinedOrNeverChargedKeepsTheHold(ProviderResult $result): void
    {
        [$hold, $payment] = $this->pay();

        self::assertSame(FinishOutcome::Failed, $this->finisher->finish($payment, $result));

        $this->assertState($hold, $payment, ['failed', 'active', 'open', null]);
        self::assertSame(1, $this->spotsTaken());
        self::assertSame(0, $this->rowCount('outbox_emails'));
        self::assertSame(0, $this->rowCount('refunds'));
    }

    public function testParticipantCanBeRegisteredElsewhereAfterAFailure(): void
    {
        $this->distanceId = $this->fixtures->distance($this->eventId, capacity: 2);
        [, $payment] = $this->pay();
        $other = $this->hold('other@example.com');
        self::assertSame(CheckoutOutcome::RegistrationInProgress, $this->start($other, 'Ana Lima')->outcome);

        $this->finisher->finish($payment, ProviderResult::Declined);

        self::assertSame(CheckoutOutcome::Started, $this->start($other, 'Ana Lima')->outcome);
    }

    public function testLatePaymentTakesASpotThatIsLeft(): void
    {
        [$hold, $payment] = $this->pay();
        $this->expireKeptHold($hold);
        self::assertSame(0, $this->spotsTaken());

        self::assertSame(FinishOutcome::Confirmed, $this->finisher->finish($payment, ProviderResult::Charged));

        // The hold stays expired: it isn't what the runner got in with.
        $this->assertState($hold, $payment, ['paid', 'expired', 'completed', 'confirmed']);
        self::assertSame(1, $this->spotsTaken());
        self::assertSame(0, $this->rowCount('refunds'));
        $this->assertOneEmail('runner@example.com', 'You are registered for City Run');
    }

    public function testLatePaymentIsRefundedWhenSoldOut(): void
    {
        [$hold, $payment] = $this->pay('ana@example.com', 'Ana Lima');
        $this->expireKeptHold($hold);
        $this->hold('other@example.com');

        self::assertSame(FinishOutcome::Refunded, $this->finisher->finish($payment, ProviderResult::Charged));

        $this->assertState($hold, $payment, ['paid', 'expired', 'refunded', null]);
        self::assertSame(1, $this->spotsTaken());
        $refunds = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT
                payment_id,
                amount_cents,
                status,
                request_key,
                next_attempt_at
            FROM refunds;
            SQL);
        self::assertCount(1, $refunds);
        self::assertSame([$payment->id, self::PRICE_CENTS, 'pending'], \array_slice(array_values($refunds[0]), 0, 3));
        self::assertNotSame($payment->requestKey, $refunds[0]['request_key']);
        self::assertEquals($this->clock->now(), new \DateTimeImmutable($refunds[0]['next_attempt_at']));
        $this->assertOneEmail('ana@example.com', 'Your payment for City Run is being refunded');
    }

    public function testPaymentSettledInTheExtraTimeConfirms(): void
    {
        [$hold, $payment] = $this->pay();
        $this->clock->sleep(600 + 60);
        $this->expirer->expireOverdue();

        self::assertSame(FinishOutcome::Confirmed, $this->finisher->finish($payment, ProviderResult::Charged));

        $this->assertState($hold, $payment, ['paid', 'used', 'completed', 'confirmed']);
        self::assertSame(1, $this->spotsTaken());
        self::assertSame(0, $this->rowCount('refunds'));
    }

    public function testFailureInTheExtraTimeReturnsTheSpotAtOnce(): void
    {
        [$hold, $payment] = $this->pay();
        $this->clock->sleep(600 + 60);

        self::assertSame(FinishOutcome::Failed, $this->finisher->finish($payment, ProviderResult::Declined));

        $this->assertState($hold, $payment, ['failed', 'expired', 'expired', null]);
        self::assertSame(0, $this->spotsTaken());
    }

    public function testFailureAfterTheHoldExpiredChangesNoSpot(): void
    {
        [$hold, $payment] = $this->pay();
        $this->expireKeptHold($hold);
        $this->hold('other@example.com');

        self::assertSame(FinishOutcome::Failed, $this->finisher->finish($payment, ProviderResult::NeverCharged));

        $this->assertState($hold, $payment, ['failed', 'expired', 'expired', null]);
        self::assertSame(1, $this->spotsTaken());
    }

    public function testFinishingTwiceChangesNothing(): void
    {
        [$hold, $payment] = $this->pay();

        self::assertSame(FinishOutcome::Confirmed, $this->finisher->finish($payment, ProviderResult::Charged));
        self::assertSame(FinishOutcome::Confirmed, $this->finisher->finish($payment, ProviderResult::Charged));
        // The first result counts, even against a different one.
        self::assertSame(FinishOutcome::Confirmed, $this->finisher->finish($payment, ProviderResult::NeverCharged));

        $this->assertState($hold, $payment, ['paid', 'used', 'completed', 'confirmed']);
        self::assertSame(1, $this->rowCount('registrations'));
        self::assertSame(1, $this->rowCount('outbox_emails'));
        self::assertSame(1, $this->spotsTaken());
    }

    public function testRefundingTwiceCreatesOneRefund(): void
    {
        [$hold, $payment] = $this->pay();
        $this->expireKeptHold($hold);
        $otherHold = $this->hold('other@example.com');
        $this->finisher->finish($payment, ProviderResult::Charged);

        // A spot is free again, but the refund stands.
        $this->holds->release($this->accountOf($otherHold), $otherHold->holdId);
        self::assertSame(FinishOutcome::Refunded, $this->finisher->finish($payment, ProviderResult::Charged));

        self::assertSame(1, $this->rowCount('refunds'));
        self::assertSame(1, $this->rowCount('outbox_emails'));
        self::assertSame(0, $this->spotsTaken());
    }

    /**
     * The late repeat must not delete the registration that the retry reserved.
     */
    public function testRepeatingAFailureLeavesTheRetryAlone(): void
    {
        [$hold, $first] = $this->pay();
        $this->finisher->finish($first, ProviderResult::Declined);
        $retry = $this->start($hold, 'Ana Lima', 'retry')->payment;

        self::assertSame(FinishOutcome::Failed, $this->finisher->finish($first, ProviderResult::Declined));

        $this->assertState($hold, $retry, ['pending', 'active', 'open', 'pending']);
        self::assertSame(FinishOutcome::Confirmed, $this->finisher->finish($retry, ProviderResult::Charged));
        self::assertSame(FinishOutcome::Failed, $this->finisher->finish($first, ProviderResult::Declined));
    }

    /**
     * The provider promises this can't happen (D-19). If it does, someone has to return the money.
     */
    public function testAChargeForAFailedPaymentIsLogged(): void
    {
        [$hold, $payment] = $this->pay();
        $this->finisher->finish($payment, ProviderResult::NeverCharged);
        self::assertSame([], $this->log->getRecords());

        self::assertSame(FinishOutcome::Failed, $this->finisher->finish($payment, ProviderResult::Charged));

        $this->assertState($hold, $payment, ['failed', 'active', 'open', null]);
        self::assertSame(1, $this->spotsTaken());
        self::assertSame([0, 0], [$this->rowCount('refunds'), $this->rowCount('outbox_emails')]);
        self::assertCount(1, $this->log->getRecords());
        $record = $this->log->getRecords()[0];
        self::assertSame(['Error', 'Charged for a payment marked failed'], [$record->level->name, $record->message]);
        self::assertSame(['payment_id' => $payment->id, 'request_id' => $payment->requestId], $record->context);
        self::assertStringNotContainsString($payment->requestKey, json_encode($record->toArray()));
    }

    public function testAFailingExpiryDoesNotHideTheOutcome(): void
    {
        [$hold, $payment] = $this->pay();
        $this->clock->sleep(600 + 60);
        // With no spot to release, expiring the hold throws.
        $this->setSpotsTaken(0);

        self::assertSame(FinishOutcome::Failed, $this->finisher->finish($payment, ProviderResult::Declined));

        $this->assertState($hold, $payment, ['failed', 'active', 'open', null]);
        self::assertCount(1, $this->log->getRecords());
        $record = $this->log->getRecords()[0];
        self::assertSame(['Error', 'Could not expire a hold'], [$record->level->name, $record->message]);
        self::assertSame($hold->holdId, $record->context['hold_id']);
        self::assertInstanceOf(\LogicException::class, $record->context['exception']);

        // What the worker does in its next round.
        $this->setSpotsTaken(1);
        self::assertSame(1, $this->expirer->expireOverdue());
        $this->assertState($hold, $payment, ['failed', 'expired', 'expired', null]);
        self::assertSame(0, $this->spotsTaken());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAFailureRollsEverythingBack(bool $late): void
    {
        [$hold, $payment] = $this->pay();
        if ($late) {
            $this->expireKeptHold($hold);
        }
        $db = new class($this->db->getParams(), $this->db->getDriver()) extends Connection {
            public function executeStatement(string $sql, array $params = [], array $types = []): int|string
            {
                if (str_contains($sql, 'outbox_emails')) {
                    throw new \RuntimeException('made to fail');
                }

                return parent::executeStatement($sql, $params, $types);
            }
        };

        try {
            $this->finisherOn($db)->finish($payment, ProviderResult::Charged);
            self::fail('The email insert should have thrown.');
        } catch (\RuntimeException $e) {
            self::assertSame('made to fail', $e->getMessage());
        }

        $this->assertState($hold, $payment, $late ? ['pending', 'expired', 'expired', 'pending'] : ['pending', 'active', 'open', 'pending']);
        self::assertSame($late ? 0 : 1, $this->spotsTaken());
        self::assertSame(0, $this->rowCount('outbox_emails'));
    }

    /**
     * Paid, but with nothing to confirm. It must not look finished, or the runner would have
     * neither a registration nor a refund.
     */
    public function testAMissingRegistrationLeavesThePaymentPending(): void
    {
        [$hold, $payment] = $this->pay();
        $this->db->executeStatement('DELETE FROM registrations');

        try {
            $this->finisher->finish($payment, ProviderResult::Charged);
            self::fail('There was nothing to confirm.');
        } catch (\LogicException $e) {
            self::assertSame("Order {$hold->orderId} has no pending registration to confirm.", $e->getMessage());
        }

        $this->assertState($hold, $payment, ['pending', 'active', 'open', null]);
    }

    public function testCounterCheckIncludesRegistrations(): void
    {
        // Confirmed in time.
        [, $inTime] = $this->pay('a@example.com', 'Runner A');
        $this->finisher->finish($inTime, ProviderResult::Charged);
        // Late, and refunded: the other distance sold out meanwhile.
        $soldOut = $this->distanceId = $this->fixtures->distance($this->eventId, capacity: 1);
        [$hold, $refunded] = $this->pay('b@example.com', 'Runner B');
        $this->expireKeptHold($hold);
        $this->hold('c@example.com');
        $this->finisher->finish($refunded, ProviderResult::Charged);
        // Late, and confirmed on a new spot. Next to it a pending payment whose hold expired.
        $roomLeft = $this->distanceId = $this->fixtures->distance($this->eventId, capacity: 5);
        [$lateHold, $late] = $this->pay('d@example.com', 'Runner D');
        [$expiredHold] = $this->pay('e@example.com', 'Runner E');
        $this->expireKeptHold($lateHold);
        $this->expirer->expire($expiredHold->holdId);
        $this->finisher->finish($late, ProviderResult::Charged);

        self::assertSame([], (new CounterCheck($this->db, new SpotCounter($this->db)))->differences());

        // The hold of c@example.com ended during the later wait, but nobody has expired it yet.
        self::assertSame([1, 1], [$this->spotsTaken($soldOut), $this->spotsTaken($roomLeft)]);
        $this->expirer->expireOverdue();
        self::assertSame(0, $this->spotsTaken($soldOut));
        self::assertSame([], (new CounterCheck($this->db, new SpotCounter($this->db)))->differences());
    }

    public function testPaymentCheckFindsEachProblem(): void
    {
        $this->distanceId = $this->fixtures->distance($this->eventId, capacity: 10);
        $command = new CommandTester((new Application(static::$kernel))->find('app:payments:check'));
        // Every healthy state: confirmed, refunded, failed and pending.
        [, $confirmed] = $this->pay('a@example.com', 'Runner A');
        $this->finisher->finish($confirmed, ProviderResult::Charged);
        [, $failed] = $this->pay('b@example.com', 'Runner B');
        $this->finisher->finish($failed, ProviderResult::Declined);
        $this->pay('c@example.com', 'Runner C');
        $this->payThenRefund('d@example.com', 'Runner D');
        self::assertSame(0, $command->execute([]), $command->getDisplay());
        self::assertSame('', $command->getDisplay());

        [$paidHold, $paid] = $this->pay('e@example.com', 'Runner E');
        [$orphanHold, $orphan] = $this->pay('f@example.com', 'Runner F');
        [$unreservedHold, $unreserved] = $this->pay('g@example.com', 'Runner G');
        $this->payments->markPaid($paid->id);
        $this->deleteRegistration($paidHold);
        $this->payments->markFailed($orphan->id);
        $this->deleteRegistration($unreservedHold);

        self::assertSame(1, $command->execute([]));
        self::assertSame([
            "Payment {$paid->id}: paid, without a confirmed registration or a refund",
            "Order {$orphanHold->orderId}: pending registration without a pending payment",
            "Payment {$unreserved->id}: pending, without a pending registration",
        ], explode("\n", trim($command->getDisplay())));
    }

    public function testPaymentCheckReportsARefusedRefund(): void
    {
        $command = new CommandTester((new Application(static::$kernel))->find('app:payments:check'));
        $this->payThenRefund('a@example.com', 'Runner A');
        self::assertSame(0, $command->execute([]), $command->getDisplay());

        $this->refuseRefunds();

        self::assertSame(1, $command->execute([]));
        self::assertSame('Refund 1: refused by the provider, for payment 1', trim($command->getDisplay()));
    }

    public function testPaymentCheckIsNotFooledByAPaymentFinishedWhileItRuns(): void
    {
        $this->payThenRefund('a@example.com', 'Runner A');
        [, $payment] = $this->pay();
        // Finishes the payment and refuses the refund, on the test's connection, after the
        // check has read the payments and just before it reads the registrations.
        $db = new class($this->db->getParams(), $this->db->getDriver()) extends Connection {
            public ?\Closure $beforeReadingRegistrations = null;

            public function fetchAllKeyValue(string $query, array $params = [], array $types = []): array
            {
                if (str_contains($query, 'FROM registrations')) {
                    ($this->beforeReadingRegistrations)();
                }

                return parent::fetchAllKeyValue($query, $params, $types);
            }
        };
        $finished = [];
        $db->beforeReadingRegistrations = function () use ($payment, &$finished): void {
            $finished[] = $this->finisher->finish($payment, ProviderResult::Charged);
            $this->refuseRefunds();
        };
        $output = new BufferedOutput();
        $requestIds = new RequestIdSubscriber();
        $command = new PaymentCheckCommand(
            $db,
            new PaymentStore($db, $this->clock, $requestIds),
            new RefundService($db, $this->clock, new FakePaymentProvider(), $requestIds, new NullLogger()),
        );

        $exitCode = $command($output);

        self::assertSame([FinishOutcome::Confirmed], $finished, 'no payment was finished during the check');
        self::assertSame('', $output->fetch());
        self::assertSame(0, $exitCode);
    }

    private function finisherOn(Connection $db): RegistrationFinisher
    {
        $spots = new SpotCounter($db);
        $requestIds = new RequestIdSubscriber();

        return new RegistrationFinisher(
            $db,
            new PaymentStore($db, $this->clock, $requestIds),
            new RefundService($db, $this->clock, new FakePaymentProvider(), $requestIds, new NullLogger()),
            $spots,
            new HoldExpirer($db, $spots, $this->clock, new NullLogger()),
            new EventCatalog($db),
            new AccountRepository($db),
            new Outbox($db, $this->clock, $requestIds),
            $this->clock,
            new Logger('test', [$this->log]),
        );
    }

    private function hold(string $email): HoldView
    {
        return $this->holds->startHold($this->fixtures->account($email), $this->distanceId)->hold;
    }

    private function start(HoldView $hold, string $name, string $requestKey = ''): CheckoutResult
    {
        $participant = ParticipantDetails::fromArray([
            'participant' => [
                'name' => $name,
                'birthDate' => '1990-05-17',
                'emergencyContact' => ['name' => 'Rui Lima', 'phone' => '555-0100'],
            ],
            'waiverAccepted' => true,
        ]);

        return $this->checkout->start($this->accountOf($hold), $hold->orderId, $participant, 'key-'.$hold->orderId.$requestKey);
    }

    /**
     * @return array{HoldView, Payment} A hold on the current distance and its pending payment.
     */
    private function pay(string $email = 'runner@example.com', string $name = 'Ana Lima'): array
    {
        $hold = $this->hold($email);

        return [$hold, $this->start($hold, $name)->payment];
    }

    /**
     * Moves the clock past the 2 extra minutes, so the hold ends with its payment pending.
     */
    private function expireKeptHold(HoldView $hold): void
    {
        $this->clock->sleep(600 + 120);
        self::assertTrue($this->expirer->expire($hold->holdId));
    }

    private function payThenRefund(string $email, string $name): void
    {
        $distanceId = $this->distanceId;
        $this->distanceId = $this->fixtures->distance($this->eventId, capacity: 1);
        [$hold, $payment] = $this->pay($email, $name);
        $this->expireKeptHold($hold);
        $this->hold('blocker@example.com');
        self::assertSame(FinishOutcome::Refunded, $this->finisher->finish($payment, ProviderResult::Charged));
        $this->distanceId = $distanceId;
    }

    private function refuseRefunds(): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE refunds
            SET status = 'refused';
            SQL);
    }

    private function deleteRegistration(HoldView $hold): void
    {
        $this->db->executeStatement(<<<'SQL'
            DELETE FROM registrations
            WHERE order_id = :order_id;
            SQL, ['order_id' => $hold->orderId]);
    }

    private function accountOf(HoldView $hold): int
    {
        return $this->db->fetchOne(<<<'SQL'
            SELECT
                account_id
            FROM orders
            WHERE id = :id;
            SQL, ['id' => $hold->orderId]);
    }

    /**
     * @param array{string, string, string, string|null} $expected Statuses of the payment, the
     *                                                             hold, the order and the
     *                                                             registration, null for none.
     */
    private function assertState(HoldView $hold, Payment $payment, array $expected): void
    {
        $row = $this->db->fetchNumeric(
            <<<'SQL'
                SELECT
                    p.status,
                    h.status,
                    o.status,
                    r.status
                FROM orders AS o
                INNER JOIN holds AS h
                    ON h.order_id = o.id
                INNER JOIN payments AS p
                    ON p.id = :payment_id
                    AND p.order_id = o.id
                LEFT JOIN registrations AS r
                    ON r.order_id = o.id
                WHERE o.id = :order_id;
                SQL,
            ['payment_id' => $payment->id, 'order_id' => $hold->orderId],
        );

        self::assertSame($expected, $row);
    }

    /**
     * The only email queued, and it names everything the runner needs (RUN-6).
     */
    private function assertOneEmail(string $recipient, string $subject): void
    {
        $emails = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT
                recipient,
                subject,
                body,
                status,
                attempts,
                next_attempt_at
            FROM outbox_emails;
            SQL);
        self::assertCount(1, $emails);
        self::assertSame([$recipient, $subject, 'pending', 0], [$emails[0]['recipient'], $emails[0]['subject'], $emails[0]['status'], $emails[0]['attempts']]);
        self::assertEquals($this->clock->now(), new \DateTimeImmutable($emails[0]['next_attempt_at']));
        foreach (['City Run', '10K', '2027-06-12', 'Ana Lima', '45.05 CAD'] as $detail) {
            self::assertStringContainsString($detail, $emails[0]['body']);
        }
    }

    private function setSpotsTaken(int $spotsTaken): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET spots_taken = :spots_taken
            WHERE id = :id;
            SQL, ['spots_taken' => $spotsTaken, 'id' => $this->distanceId]);
    }

    private function spotsTaken(?int $distanceId = null): int
    {
        return $this->db->fetchOne(<<<'SQL'
            SELECT
                spots_taken
            FROM distances
            WHERE id = :id;
            SQL, ['id' => $distanceId ?? $this->distanceId]);
    }

    private function rowCount(string $table): int
    {
        return $this->db->fetchOne('SELECT count(*) FROM '.$this->db->quoteSingleIdentifier($table));
    }
}
