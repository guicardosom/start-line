<?php

namespace App\Tests\Registration;

use App\Payments\PaymentProvider;
use App\Payments\ProviderResult;
use App\Registration\CheckoutService;
use App\Registration\HoldService;
use App\Registration\HoldView;
use App\Registration\ParticipantDetails;
use App\Registration\PaymentSettler;
use App\Registration\PayOutcome;
use App\Shared\RequestIdSubscriber;
use App\Tests\Support\ApiRequests;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\FakePaymentProvider;
use App\Tests\Support\Fixtures;
use Monolog\Formatter\JsonFormatter;
use Monolog\LogRecord;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/**
 * Uses the app's own services. mockTime() replaces the clock that all of them read.
 */
final class PaymentSettlerTest extends DatabaseTestCase
{
    use ApiRequests;
    use ClockSensitiveTrait;

    private Fixtures $fixtures;
    private MockClock $clock;
    private FakePaymentProvider $provider;
    private PaymentSettler $settler;
    private int $distanceId;

    protected function setUp(): void
    {
        parent::setUp();

        // A reboot would replace the fake provider, which remembers the charges.
        $this->client->disableReboot();
        $this->clock = static::mockTime();
        $this->provider = static::getContainer()->get(PaymentProvider::class);
        $this->settler = static::getContainer()->get(PaymentSettler::class);
        $this->fixtures = new Fixtures($this->db);
        $this->distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 20);
    }

    public function testChargedPaymentIsConfirmed(): void
    {
        $this->provider->losesAnswer = true;
        self::assertSame(PayOutcome::Pending, $this->pay($this->hold(1), 'key-1'));
        $this->clock->sleep(30);

        self::assertSame(1, $this->settler->settleDue());

        self::assertSame(['key-1' => 'paid'], $this->payments());
        self::assertSame(['confirmed'], $this->registrations());
        self::assertSame(['key-1'], $this->provider->closes);
        self::assertCount(1, $this->provider->charges);
        self::assertSame(0, $this->settler->settleDue());
    }

    public function testNeverChargedPaymentFailsAndCanBeRetried(): void
    {
        $hold = $this->hold(1);
        $this->payWithoutAnswer($hold, 'key-1');
        $this->clock->sleep(30);

        self::assertSame(1, $this->settler->settleDue());

        self::assertSame(['key-1' => 'failed'], $this->payments());
        self::assertSame([], $this->registrations());

        self::assertSame(PayOutcome::Confirmed, $this->pay($hold, 'key-2'));
        self::assertSame(['key-1' => 'failed', 'key-2' => 'paid'], $this->payments());
        self::assertSame(['confirmed'], $this->registrations());
    }

    public function testPaymentNotYetDueIsLeftAlone(): void
    {
        $this->payWithoutAnswer($this->hold(1), 'key-1');
        $this->clock->sleep(29);

        self::assertSame(0, $this->settler->settleDue());

        self::assertSame([], $this->provider->closes);
        self::assertSame(['key-1' => 'pending'], $this->payments());
    }

    public function testOneThatAlwaysFailsDoesNotBlockTheRest(): void
    {
        $this->pendingPayments(3);
        $this->provider->unreachableKeys = ['key-1'];

        self::assertSame(2, $this->settler->settleDue());

        self::assertSame(['key-1', 'key-2', 'key-3'], $this->provider->closes);
        self::assertSame(['key-1' => 'pending', 'key-2' => 'failed', 'key-3' => 'failed'], $this->payments());

        $this->clock->sleep(30);
        self::assertSame(0, $this->settler->settleDue());
        self::assertSame(['key-1', 'key-2', 'key-3', 'key-1'], $this->provider->closes);
    }

    public function testThreeThatAlwaysFailDelayTheRestByOneRound(): void
    {
        $this->pendingPayments(4);
        $this->provider->unreachableKeys = ['key-1', 'key-2', 'key-3'];

        self::assertSame(0, $this->settler->settleDue());
        self::assertSame(['key-1', 'key-2', 'key-3'], $this->provider->closes);

        $this->clock->sleep(30);
        self::assertSame(1, $this->settler->settleDue());

        self::assertSame('key-4', $this->provider->closes[3]);
    }

    /**
     * Six calls get no answer, but never three in a row: key-3 is settled, and for key-6 the
     * provider does answer, although that can't be saved.
     */
    public function testUnansweredCallsThatAreNotInARowDoNotEndTheRound(): void
    {
        $this->pendingPayments(9);
        $this->provider->unreachableKeys = ['key-1', 'key-2', 'key-4', 'key-5', 'key-7', 'key-8'];
        $this->makeUnfinishable('key-6');

        self::assertSame(2, $this->settler->settleDue());

        self::assertCount(9, $this->provider->closes);
        self::assertSame(['key-3', 'key-9'], array_keys($this->payments(), 'failed', true));
    }

    /**
     * Every call takes 31 seconds, so what was tried first is due again before the round ends.
     */
    public function testARoundTriesEachPaymentOnceHoweverLongItTakes(): void
    {
        $this->pendingPayments(3);
        $this->makeUnfinishable('key-1');
        $this->payWithoutAnswer($this->hold(4), 'key-4', 'Runner 4');
        $this->provider->beforeAnswer = fn () => $this->clock->sleep(31);

        // Without a limit, a round that never ends would hang this test.
        $settled = $this->settler->settleDue(fn (): bool => \count($this->provider->closes) >= 20);

        self::assertSame(2, $settled);
        // key-4 fell due during the round, so it waits for the next one.
        self::assertSame(['key-1', 'key-2', 'key-3'], $this->provider->closes);
    }

    /**
     * The provider answered, but finish() can't save it. That says nothing about the others,
     * so the round carries on.
     */
    public function testOneThatCannotBeFinishedIsLoggedAndSkipped(): void
    {
        $this->pendingPayments(2);
        $this->makeUnfinishable('key-1');

        self::assertSame(1, $this->settler->settleDue());

        self::assertSame(['key-1' => 'pending', 'key-2' => 'failed'], $this->payments());
        $record = $this->logged('Could not settle a payment');
        self::assertSame('Error', $record->level->name);
        self::assertSame(1, $record->context['payment_id']);
        self::assertInstanceOf(\LogicException::class, $record->context['exception']);
    }

    public function testRoundEndsWhenTheProviderIsDown(): void
    {
        $this->pendingPayments(10);
        $this->provider->unreachable = true;

        self::assertSame(0, $this->settler->settleDue());

        self::assertCount(3, $this->provider->closes);
        self::assertSame(['Warning', 'Warning', 'Warning'], array_map(
            fn (LogRecord $record): string => $record->level->name,
            $this->allLogged('No answer about a pending payment'),
        ));

        $this->provider->unreachable = false;
        $this->clock->sleep(30);
        self::assertSame(10, $this->settler->settleDue());
    }

    public function testStopsBetweenPaymentsWhenAsked(): void
    {
        $this->pendingPayments(3);

        self::assertSame(2, $this->settler->settleDue(fn (): bool => 2 === \count($this->provider->closes)));

        // The third wasn't claimed, so the next worker can take it at once.
        self::assertSame(1, $this->settler->settleDue());
    }

    /**
     * The process that charges is really killed, between the charge and finish() (AT-5).
     */
    public function testCrashBetweenChargeAndRecord(): void
    {
        $hold = $this->hold(1);
        $chargesFile = tempnam(sys_get_temp_dir(), 'charges');
        try {
            $process = new Process(
                ['php', 'bin/console', 'app:order:pay', (string) $this->accountOf($hold), (string) $hold->orderId, '--env=test'],
                env: ['FAKE_PAYMENTS_FILE' => $chargesFile, 'FAKE_PAYMENTS_KILL' => '1'],
            );
            $process->setInput(json_encode(['requestKey' => 'key-1'] + Fixtures::paymentBody()));
            try {
                $process->run();
            } catch (ProcessSignaledException) {
                // Symfony throws this when a process was killed, which is the point here.
            }

            self::assertSame(\SIGKILL, $process->getTermSignal(), $process->getErrorOutput());
            self::assertSame(['key-1'], file($chargesFile, \FILE_IGNORE_NEW_LINES));
        } finally {
            unlink($chargesFile);
        }
        self::assertSame(['key-1' => 'pending'], $this->payments());
        self::assertSame(['pending'], $this->registrations());

        // This process has its own fake, so it is told what the other one did.
        $this->provider->results['key-1'] = ProviderResult::Charged;
        $this->clock->sleep(60);
        self::assertSame(1, $this->settler->settleDue());

        self::assertSame(['key-1' => 'paid'], $this->payments());
        self::assertSame(['confirmed'], $this->registrations());
        self::assertSame([], $this->provider->charges, 'it charged again');
    }

    /**
     * NFR-12: the ID the runner's request got is on everything the worker does for it.
     */
    public function testTheRequestIdFollowsThePaymentIntoTheWorker(): void
    {
        $key = 'first-request-key-0001';
        $hold = $this->hold(1);
        $this->signInAs($this->accountOf($hold));
        $this->provider->losesAnswer = true;
        $this->client->jsonRequest('POST', "/orders/{$hold->orderId}/payments", Fixtures::paymentBody(), ['HTTP_IDEMPOTENCY_KEY' => $key]);
        self::assertResponseStatusCodeSame(202);
        $requestId = $this->client->getResponse()->headers->get('X-Request-Id');
        // Another request, so that its ID is the current one when the worker starts.
        $this->client->request('GET', '/health');
        $current = static::getContainer()->get(RequestIdSubscriber::class)->currentRequestId();
        self::assertNotSame($requestId, $current);
        $log = static::getContainer()->get('monolog.handler.test');
        $log->clear();

        $this->provider->unreachable = true;
        $this->clock->sleep(30);
        $this->settler->settleDue();
        $this->provider->unreachable = false;
        $this->clock->sleep(30);
        self::assertSame(1, $this->settler->settleDue());

        foreach (['No answer about a pending payment', 'Settled a payment'] as $message) {
            $record = $this->logged($message);
            self::assertSame($requestId, $record->extra['request_id']);
            self::assertSame(1, $record->context['payment_id']);
            $line = (new JsonFormatter())->format($record);
            foreach ([$key, 'tok_ok', 'Ana', 'Lima', '1990', '@example.com'] as $private) {
                self::assertStringNotContainsString($private, $line);
            }
        }
        // The email is sent in a later round, which finds the ID here.
        self::assertSame($requestId, $this->db->fetchOne('SELECT request_id FROM outbox_emails'));
        self::assertSame($current, static::getContainer()->get(RequestIdSubscriber::class)->currentRequestId());
    }

    /**
     * finish() logs this one itself.
     */
    public function testALineLoggedWhileFinishingHasTheRequestIdToo(): void
    {
        $this->payWithoutAnswer($this->hold(1), 'key-1');
        $this->db->executeStatement(<<<'SQL'
            UPDATE payments
            SET request_id = 'the-request';
            SQL);
        // The hold is overdue, and with no spot to release, expiring it throws.
        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET spots_taken = 0;
            SQL);
        $this->clock->sleep(660);

        self::assertSame(1, $this->settler->settleDue());

        self::assertSame('the-request', $this->logged('Could not expire a hold')->extra['request_id']);
    }

    private function hold(int $number): HoldView
    {
        $accountId = $this->fixtures->account("runner{$number}@example.com");

        return static::getContainer()->get(HoldService::class)->startHold($accountId, $this->distanceId)->hold;
    }

    private function pay(HoldView $hold, string $requestKey, string $name = 'Ana Lima'): PayOutcome
    {
        $participant = ParticipantDetails::fromArray(Fixtures::paymentBody($name));

        return static::getContainer()->get(CheckoutService::class)
            ->pay($this->accountOf($hold), $hold->orderId, $participant, $requestKey, 'tok_ok')->outcome;
    }

    /**
     * The charge never reaches the provider, which recovers afterwards.
     */
    private function payWithoutAnswer(HoldView $hold, string $requestKey, string $name = 'Ana Lima'): void
    {
        $this->provider->unreachable = true;
        self::assertSame(PayOutcome::Pending, $this->pay($hold, $requestKey, $name));
        $this->provider->unreachable = false;
    }

    /**
     * Payments key-1, key-2 and so on, all due, in that order. None was charged.
     */
    private function pendingPayments(int $count): void
    {
        for ($i = 1; $i <= $count; ++$i) {
            $this->payWithoutAnswer($this->hold($i), 'key-'.$i, 'Runner '.$i);
            $this->clock->sleep(1);
        }
        $this->clock->sleep(30);
    }

    /**
     * The runner was charged, but there is no registration left to confirm, so finish() throws.
     */
    private function makeUnfinishable(string $requestKey): void
    {
        $this->provider->results[$requestKey] = ProviderResult::Charged;
        $this->db->executeStatement(<<<'SQL'
            DELETE FROM registrations
            WHERE order_id = (
                SELECT
                    order_id
                FROM payments
                WHERE request_key = :request_key
            );
            SQL, ['request_key' => $requestKey]);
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
     * @return array<string, string> Request key => status.
     */
    private function payments(): array
    {
        return $this->db->fetchAllKeyValue(<<<'SQL'
            SELECT
                request_key,
                status
            FROM payments
            ORDER BY id;
            SQL);
    }

    /**
     * @return list<string> Statuses.
     */
    private function registrations(): array
    {
        return $this->db->fetchFirstColumn('SELECT status FROM registrations');
    }

    /**
     * The only record with this message.
     */
    private function logged(string $message): LogRecord
    {
        $records = $this->allLogged($message);
        self::assertCount(1, $records, $message);

        return $records[0];
    }

    /**
     * @return list<LogRecord>
     */
    private function allLogged(string $message): array
    {
        return array_values(array_filter(
            static::getContainer()->get('monolog.handler.test')->getRecords(),
            fn (LogRecord $record): bool => $message === $record->message,
        ));
    }
}
