<?php

namespace App\Tests\Payments;

use App\Payments\Payment;
use App\Payments\PaymentProvider;
use App\Payments\PaymentStatus;
use App\Payments\PaymentStore;
use App\Shared\RequestIdSubscriber;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\FakePaymentProvider;
use App\Tests\Support\Fixtures;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class PaymentStoreTest extends DatabaseTestCase
{
    private Fixtures $fixtures;
    private MockClock $clock;
    private RequestIdSubscriber $requestIds;
    private PaymentStore $payments;
    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new Fixtures($this->db);
        $this->clock = new MockClock('2027-01-10T12:00:00+00:00');
        $this->requestIds = new RequestIdSubscriber();
        $this->payments = new PaymentStore($this->db, $this->clock, $this->requestIds);
        $this->orderId = $this->fixtures->order($this->fixtures->account());
    }

    public function testStartsAPendingPayment(): void
    {
        $payment = $this->start();

        self::assertSame($this->orderId, $payment->orderId);
        self::assertSame('key-1', $payment->requestKey);
        self::assertSame(4500, $payment->amountCents);
        self::assertSame(PaymentStatus::Pending, $payment->status);
        self::assertNull($payment->requestId);
        self::assertSame($this->clock->now()->getTimestamp(), $this->timestamp('created_at', $payment));
        self::assertSame($this->clock->now()->getTimestamp() + 30, $this->timestamp('next_check_at', $payment));
        self::assertNull($this->timestamp('finished_at', $payment));
    }

    public function testKeepsTheIdOfTheRequestThatStartedIt(): void
    {
        $kernel = static::$kernel;
        $this->requestIds->onRequest(new RequestEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST));

        $payment = $this->start();

        self::assertNotNull($payment->requestId);
        self::assertSame($this->requestIds->currentRequestId(), $payment->requestId);
        self::assertSame($payment->requestId, $this->payments->findByRequestKey('key-1')->requestId);
    }

    public function testATakenKeyStartsNothing(): void
    {
        $this->start();
        $otherOrder = $this->fixtures->order($this->fixtures->account('other@example.com'));

        self::assertNull($this->payments->start($otherOrder, 4500, 'key-1'));
        self::assertNull($this->payments->start($this->orderId, 4500, 'key-1'));
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM payments'));
    }

    public function testFindsByRequestKey(): void
    {
        $started = $this->start();

        self::assertEquals($started, $this->payments->findByRequestKey('key-1'));
        self::assertNull($this->payments->findByRequestKey('key-2'));
    }

    public function testLatestForOrderIsTheNewestPayment(): void
    {
        self::assertNull($this->payments->latestForOrder($this->orderId));
        $this->payments->markFailed($this->start()->id);
        $second = $this->start('key-2');

        self::assertEquals($second, $this->payments->latestForOrder($this->orderId));
    }

    public function testMarksPaidOnlyOnce(): void
    {
        $payment = $this->start();

        self::assertTrue($this->payments->markPaid($payment->id));
        self::assertFalse($this->payments->markPaid($payment->id));
        self::assertFalse($this->payments->markFailed($payment->id));
        self::assertSame(PaymentStatus::Paid, $this->payments->findByRequestKey('key-1')->status);
        self::assertSame($this->clock->now()->getTimestamp(), $this->timestamp('finished_at', $payment));
    }

    public function testMarksFailedOnlyOnce(): void
    {
        $payment = $this->start();

        self::assertTrue($this->payments->markFailed($payment->id));
        self::assertFalse($this->payments->markFailed($payment->id));
        self::assertFalse($this->payments->markPaid($payment->id));
        self::assertSame(PaymentStatus::Failed, $this->payments->findByRequestKey('key-1')->status);
    }

    public function testClaimsADuePaymentOnceEvery30Seconds(): void
    {
        $payment = $this->start();
        $this->clock->sleep(29);
        self::assertNull($this->payments->claimDue($this->clock->now()));

        $this->clock->sleep(1);
        self::assertEquals($payment, $this->payments->claimDue($this->clock->now()));
        self::assertNull($this->payments->claimDue($this->clock->now()));

        // Nobody finished it, so it is due again.
        $this->clock->sleep(30);
        self::assertEquals($payment, $this->payments->claimDue($this->clock->now()));
    }

    public function testClaimsTheLongestWaitingFirstAndOnlyPendingOnes(): void
    {
        $first = $this->start();
        $this->clock->sleep(1);
        $this->orderId = $this->fixtures->order($this->fixtures->account('other@example.com'));
        $second = $this->start('key-2');
        $this->clock->sleep(60);

        self::assertSame($first->id, $this->payments->claimDue($this->clock->now())->id);
        self::assertSame($second->id, $this->payments->claimDue($this->clock->now())->id);

        $this->payments->markPaid($first->id);
        $this->payments->markFailed($second->id);
        $this->clock->sleep(60);
        self::assertNull($this->payments->claimDue($this->clock->now()));
    }

    public function testClaimsNothingThatFellDueAfterTheGivenTime(): void
    {
        $payment = $this->start();
        $dueAt = $this->clock->now()->modify('+30 seconds');
        $this->clock->sleep(60);

        self::assertNull($this->payments->claimDue($dueAt->modify('-1 second')));
        self::assertSame($payment->id, $this->payments->claimDue($dueAt)->id);
        // The next try counts from now, not from the given time.
        self::assertSame($this->clock->now()->getTimestamp() + 30, $this->timestamp('next_check_at', $payment));
    }

    public function testASecondWorkerClaimsAnotherPaymentWithoutWaiting(): void
    {
        $first = $this->start();
        $this->clock->sleep(1);
        $this->orderId = $this->fixtures->order($this->fixtures->account('other@example.com'));
        $second = $this->start('key-2');
        $this->clock->sleep(60);

        // The other worker is a second database connection, which keeps its claim
        // uncommitted, so the row stays locked.
        $other = DriverManager::getConnection($this->db->getParams());
        $other->beginTransaction();
        try {
            self::assertSame($first->id, (new PaymentStore($other, $this->clock, $this->requestIds))->claimDue($this->clock->now())->id);

            // Without SKIP LOCKED the claim would wait for that lock for ever, because
            // only this process can release it. The timeout turns that into a failure.
            $this->db->executeStatement("SET lock_timeout = '2s'");
            try {
                self::assertSame($second->id, $this->payments->claimDue($this->clock->now())->id);
                // The only other due payment is locked, so there is nothing to take.
                self::assertNull($this->payments->claimDue($this->clock->now()));
            } finally {
                $this->db->executeStatement('RESET lock_timeout');
            }
        } finally {
            $other->rollBack();
            $other->close();
        }
    }

    public function testTestsGetTheFakeProvider(): void
    {
        self::assertInstanceOf(FakePaymentProvider::class, static::getContainer()->get(PaymentProvider::class));
    }

    private function start(string $requestKey = 'key-1'): Payment
    {
        return $this->payments->start($this->orderId, 4500, $requestKey);
    }

    private function timestamp(string $column, Payment $payment): ?int
    {
        $value = $this->db->fetchOne(
            sprintf(
                <<<'SQL'
                    SELECT
                        %s
                    FROM payments
                    WHERE id = :id;
                    SQL,
                $this->db->quoteSingleIdentifier($column),
            ),
            ['id' => $payment->id],
        );

        return null === $value ? null : (new \DateTimeImmutable($value))->getTimestamp();
    }
}
