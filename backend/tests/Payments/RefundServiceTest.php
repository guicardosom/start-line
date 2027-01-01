<?php

namespace App\Tests\Payments;

use App\Payments\HttpPaymentProvider;
use App\Payments\PaymentProvider;
use App\Payments\PaymentStore;
use App\Payments\ProviderResult;
use App\Payments\ProviderUnavailable;
use App\Payments\RefundService;
use App\Shared\RequestIdSubscriber;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\FakePaymentProvider;
use App\Tests\Support\Fixtures;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Monolog\Formatter\JsonFormatter;
use Monolog\LogRecord;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

final class RefundServiceTest extends DatabaseTestCase
{
    use ClockSensitiveTrait;

    private Fixtures $fixtures;
    private MockClock $clock;
    private FakePaymentProvider $provider;
    private RefundService $refunds;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = static::mockTime();
        $this->provider = static::getContainer()->get(PaymentProvider::class);
        $this->refunds = static::getContainer()->get(RefundService::class);
        $this->fixtures = new Fixtures($this->db);
    }

    public function testRefundIsSentOnce(): void
    {
        $paymentId = $this->pendingRefund('charge-1');

        self::assertSame(1, $this->refunds->sendDue());

        $refundKey = $this->refundKeys()[0];
        self::assertSame([['key' => $refundKey, 'chargeKey' => 'charge-1', 'amountCents' => 4500]], $this->provider->refunds);
        self::assertSame('sent', $this->refunds->statusFor($paymentId));
        self::assertEquals($this->clock->now(), new \DateTimeImmutable($this->db->fetchOne('SELECT sent_at FROM refunds')));

        $this->clock->sleep(60);
        self::assertSame(0, $this->refunds->sendDue());
        self::assertCount(1, $this->provider->refunds);
    }

    /**
     * The worker is really killed, after the provider refunded and before that was saved.
     */
    public function testCrashAfterRefundingRepeatsWithTheSameKey(): void
    {
        $paymentId = $this->pendingRefund('charge-1');
        $file = tempnam(sys_get_temp_dir(), 'refunds');
        try {
            $worker = new Process(
                ['php', 'bin/console', 'app:worker:external', '--rounds=1', '--env=test'],
                env: ['FAKE_PAYMENTS_FILE' => $file, 'FAKE_PAYMENTS_KILL' => '1'],
            );
            try {
                $worker->run();
            } catch (ProcessSignaledException) {
                // Symfony throws this when a process was killed, which is the point here.
            }

            self::assertSame(\SIGKILL, $worker->getTermSignal(), $worker->getErrorOutput());
            $sentByTheDeadWorker = file($file, \FILE_IGNORE_NEW_LINES);
        } finally {
            unlink($file);
        }
        self::assertCount(1, $sentByTheDeadWorker);
        self::assertSame('pending', $this->refunds->statusFor($paymentId));

        $this->clock->sleep(60);
        self::assertSame(1, $this->refunds->sendDue());

        self::assertSame($sentByTheDeadWorker, array_column($this->provider->refunds, 'key'));
        self::assertSame('sent', $this->refunds->statusFor($paymentId));
    }

    /**
     * The same gap against the real stand-in, which has to recognise the repeat.
     */
    public function testTheStandInRefundsOnceWhenItsAnswerIsLost(): void
    {
        $standIn = new HttpPaymentProvider(HttpClient::create(), 'http://payments:8080');
        $chargeKey = bin2hex(random_bytes(16));
        self::assertSame(ProviderResult::Charged, $standIn->charge($chargeKey, 4500, 'tok_ok'));
        $paymentId = $this->pendingRefund($chargeKey);
        $before = $this->refundTotals();
        $losesAnswer = new class($standIn) implements PaymentProvider {
            public function __construct(private readonly PaymentProvider $inner)
            {
            }

            public function charge(#[\SensitiveParameter] string $requestKey, int $amountCents, #[\SensitiveParameter] string $token): ProviderResult
            {
                throw new \LogicException('Not used.');
            }

            public function close(#[\SensitiveParameter] string $requestKey): ProviderResult
            {
                throw new \LogicException('Not used.');
            }

            public function refund(#[\SensitiveParameter] string $refundKey, #[\SensitiveParameter] string $chargeKey, int $amountCents): void
            {
                $this->inner->refund($refundKey, $chargeKey, $amountCents);

                throw new ProviderUnavailable('The answer was lost.');
            }
        };

        self::assertSame(0, $this->refundsOn($this->db, $losesAnswer)->sendDue());
        $this->clock->sleep(30);
        self::assertSame(1, $this->refundsOn($this->db, $standIn)->sendDue());

        self::assertSame('sent', $this->refunds->statusFor($paymentId));
        self::assertSame([$before[0] + 1, $before[1] + 4500], $this->refundTotals());
    }

    public function testRefundIsRetriedAfterTheProviderRecovers(): void
    {
        $paymentId = $this->pendingRefund('charge-1');
        $this->provider->unreachable = true;
        self::assertSame(0, $this->refunds->sendDue());
        self::assertSame('pending', $this->refunds->statusFor($paymentId));

        $this->provider->unreachable = false;
        $this->clock->sleep(29);
        self::assertSame(0, $this->refunds->sendDue());
        self::assertCount(1, $this->provider->refunds);

        $this->clock->sleep(1);
        self::assertSame(1, $this->refunds->sendDue());

        self::assertSame('sent', $this->refunds->statusFor($paymentId));
        self::assertSame($this->provider->refunds[0], $this->provider->refunds[1]);
    }

    public function testRoundEndsWhenTheProviderIsDown(): void
    {
        for ($i = 1; $i <= 10; ++$i) {
            $this->pendingRefund('charge-'.$i);
        }
        $this->provider->unreachable = true;

        self::assertSame(0, $this->refunds->sendDue());

        self::assertCount(3, $this->provider->refunds);
    }

    public function testOneThatAlwaysFailsDoesNotBlockTheRest(): void
    {
        foreach (['charge-1', 'charge-2', 'charge-3'] as $chargeKey) {
            $this->pendingRefund($chargeKey);
            $this->clock->sleep(1);
        }
        $this->provider->unreachableKeys = [$this->refundKeys()[0]];

        self::assertSame(2, $this->refunds->sendDue());
        self::assertSame(['charge-1', 'charge-2', 'charge-3'], array_column($this->provider->refunds, 'chargeKey'));

        $this->clock->sleep(30);
        self::assertSame(0, $this->refunds->sendDue());
        self::assertSame('charge-1', $this->provider->refunds[3]['chargeKey']);
    }

    /**
     * Six calls get no answer, but never three in a row: charge-3 is refunded, and charge-6 is
     * refused, which is an answer too.
     */
    public function testUnansweredCallsThatAreNotInARowDoNotEndTheRound(): void
    {
        for ($i = 1; $i <= 9; ++$i) {
            $this->pendingRefund('charge-'.$i);
            $this->clock->sleep(1);
        }
        $keys = $this->refundKeys();
        $this->provider->unreachableKeys = [$keys[0], $keys[1], $keys[3], $keys[4], $keys[6], $keys[7]];
        $this->provider->refusedChargeKeys = ['charge-6'];

        self::assertSame(2, $this->refunds->sendDue());

        self::assertCount(9, $this->provider->refunds);
    }

    /**
     * Every call takes 31 seconds, so the first refund is due again before the round ends.
     */
    public function testARoundTriesEachRefundOnceHoweverLongItTakes(): void
    {
        foreach (['charge-1', 'charge-2', 'charge-3'] as $chargeKey) {
            $this->pendingRefund($chargeKey);
            $this->clock->sleep(1);
        }
        $this->provider->unreachableKeys = [$this->refundKeys()[0]];
        $this->provider->beforeAnswer = fn () => $this->clock->sleep(31);

        self::assertSame(2, $this->refunds->sendDue());

        self::assertSame(['charge-1', 'charge-2', 'charge-3'], array_column($this->provider->refunds, 'chargeKey'));
    }

    public function testRefusedRefundsDoNotEndTheRound(): void
    {
        $refused = ['charge-1', 'charge-2', 'charge-3'];
        $paymentIds = array_map($this->pendingRefund(...), $refused);
        $this->clock->sleep(1);
        $good = $this->pendingRefund('charge-4');
        $this->provider->refusedChargeKeys = $refused;

        self::assertSame(1, $this->refunds->sendDue());

        self::assertSame('sent', $this->refunds->statusFor($good));
        $records = array_values(array_filter(
            static::getContainer()->get('monolog.handler.test')->getRecords(),
            fn (LogRecord $record): bool => 'The provider refused a refund' === $record->message,
        ));
        self::assertCount(3, $records);
        foreach ($records as $i => $record) {
            self::assertSame('Error', $record->level->name);
            self::assertSame([$i + 1, $paymentIds[$i]], [$record->context['refund_id'], $record->context['payment_id']]);
            $line = (new JsonFormatter())->format($record);
            self::assertStringNotContainsString($refused[$i], $line);
            self::assertStringNotContainsString($this->refundKeys()[$i], $line);
            self::assertSame('refused', $this->refunds->statusFor($paymentIds[$i]));
        }
    }

    public function testRefusedRefundIsNotTriedAgainUntilSomeoneSetsItBack(): void
    {
        $paymentId = $this->pendingRefund('charge-1');
        $this->provider->refusedChargeKeys = ['charge-1'];
        $this->refunds->sendDue();
        $this->provider->refusedChargeKeys = [];

        $this->clock->sleep(3600);
        self::assertSame(0, $this->refunds->sendDue());
        self::assertCount(1, $this->provider->refunds);
        self::assertSame([1 => $paymentId], $this->refunds->refused());

        // What docs/design.md says to do after a 404, once the cause is fixed.
        $this->db->executeStatement(<<<'SQL'
            UPDATE refunds
            SET status = 'pending'
            WHERE id = 1;
            SQL);

        self::assertSame(1, $this->refunds->sendDue());
        self::assertSame('sent', $this->refunds->statusFor($paymentId));
        self::assertSame($this->provider->refunds[0], $this->provider->refunds[1]);
        self::assertSame([], $this->refunds->refused());
    }

    /**
     * The same against the real stand-in, which has never seen the first two charges.
     */
    public function testTheStandInsRefusalsDoNotEndTheRound(): void
    {
        $standIn = new HttpPaymentProvider(HttpClient::create(), 'http://payments:8080');
        $unknown = [$this->pendingRefund(bin2hex(random_bytes(16))), $this->pendingRefund(bin2hex(random_bytes(16)))];
        $this->clock->sleep(1);
        $chargeKey = bin2hex(random_bytes(16));
        $standIn->charge($chargeKey, 4500, 'tok_ok');
        $good = $this->pendingRefund($chargeKey);

        self::assertSame(1, $this->refundsOn($this->db, $standIn)->sendDue());

        self::assertSame(['refused', 'refused', 'sent'], array_map($this->refunds->statusFor(...), [...$unknown, $good]));
    }

    public function testOneThatCannotBeSavedIsLoggedAndSkipped(): void
    {
        $first = $this->pendingRefund('charge-1');
        $this->clock->sleep(1);
        $second = $this->pendingRefund('charge-2');
        $db = new class($this->db->getParams(), $this->db->getDriver()) extends Connection {
            private bool $failed = false;

            public function executeStatement(string $sql, array $params = [], array $types = []): int|string
            {
                if (!$this->failed) {
                    $this->failed = true;

                    throw new \RuntimeException('made to fail');
                }

                return parent::executeStatement($sql, $params, $types);
            }
        };

        self::assertSame(1, $this->refundsOn($db, $this->provider)->sendDue());

        self::assertSame(['pending', 'sent'], [$this->refunds->statusFor($first), $this->refunds->statusFor($second)]);
    }

    public function testStopsBetweenRefundsWhenAsked(): void
    {
        $this->pendingRefund('charge-1');
        $this->pendingRefund('charge-2');

        self::assertSame(1, $this->refunds->sendDue(fn (): bool => 1 === \count($this->provider->refunds)));
        self::assertSame(1, $this->refunds->sendDue());
    }

    public function testASecondWorkerClaimsAnotherRefundWithoutWaiting(): void
    {
        $this->pendingRefund('charge-1');
        $this->clock->sleep(1);
        $this->pendingRefund('charge-2');
        // The other worker is a second database connection, in the middle of its claim.
        $other = DriverManager::getConnection($this->db->getParams());
        $other->beginTransaction();
        try {
            $other->executeStatement(<<<'SQL'
                UPDATE refunds
                SET next_attempt_at = next_attempt_at
                WHERE id = 1;
                SQL);

            // Without SKIP LOCKED this would wait for ever, because only this process can
            // release the lock. The timeout turns that into a failure.
            $this->db->executeStatement("SET lock_timeout = '2s'");
            try {
                self::assertSame(1, $this->refunds->sendDue());
            } finally {
                $this->db->executeStatement('RESET lock_timeout');
            }
        } finally {
            $other->rollBack();
            $other->close();
        }

        self::assertSame(['charge-2'], array_column($this->provider->refunds, 'chargeKey'));
    }

    /**
     * NFR-12: the ID of the request that started the payment.
     */
    public function testLogsTheRequestIdAndNoKeys(): void
    {
        $paymentId = $this->pendingRefund('charge-1');
        $this->db->executeStatement(<<<'SQL'
            UPDATE payments
            SET request_id = 'the-request';
            SQL);
        $this->provider->unreachable = true;
        $this->refunds->sendDue();
        $this->provider->unreachable = false;
        $this->clock->sleep(30);
        $this->refunds->sendDue();

        $records = array_values(array_filter(
            static::getContainer()->get('monolog.handler.test')->getRecords(),
            fn (LogRecord $record): bool => 'app' === $record->channel,
        ));
        self::assertSame(['No answer to a refund', 'Sent a refund'], array_column($records, 'message'));
        foreach ($records as $record) {
            self::assertSame('the-request', $record->extra['request_id']);
            self::assertSame([1, $paymentId], [$record->context['refund_id'], $record->context['payment_id']]);
            $line = (new JsonFormatter())->format($record);
            self::assertStringNotContainsString('charge-1', $line);
            self::assertStringNotContainsString($this->refundKeys()[0], $line);
        }
        self::assertNull(static::getContainer()->get(RequestIdSubscriber::class)->currentRequestId());
    }

    /**
     * A paid payment whose refund is due now.
     *
     * @return int The payment's ID.
     */
    private function pendingRefund(string $chargeKey): int
    {
        $payments = static::getContainer()->get(PaymentStore::class);
        $orderId = $this->fixtures->order($this->fixtures->account($chargeKey.'@example.com'), 4500);
        $payment = $payments->start($orderId, 4500, $chargeKey);
        $payments->markPaid($payment->id);
        $this->refunds->create($payment->id, 4500);

        return $payment->id;
    }

    private function refundsOn(Connection $db, PaymentProvider $provider): RefundService
    {
        return new RefundService($db, $this->clock, $provider, new RequestIdSubscriber(), new NullLogger());
    }

    /**
     * @return list<string>
     */
    private function refundKeys(): array
    {
        return $this->db->fetchFirstColumn(<<<'SQL'
            SELECT
                request_key
            FROM refunds
            ORDER BY id;
            SQL);
    }

    /**
     * @return array{int, int} How many refunds the stand-in has made, and their cents.
     */
    private function refundTotals(): array
    {
        $totals = HttpClient::create()->request('GET', 'http://payments:8080/totals')->toArray();

        return [$totals['refunds'], $totals['refundedCents']];
    }
}
