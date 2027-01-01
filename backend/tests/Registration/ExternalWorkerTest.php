<?php

namespace App\Tests\Registration;

use App\Notifications\Outbox;
use App\Payments\PaymentStore;
use App\Payments\RefundService;
use App\Registration\CheckoutService;
use App\Registration\HoldService;
use App\Registration\ParticipantDetails;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;
use Symfony\Component\Process\Process;

/**
 * Starts the real command. Its fake provider has seen no charges, so it closes every payment
 * uncharged. Its emails go nowhere (MAILER_DSN in .env.test).
 */
final class ExternalWorkerTest extends DatabaseTestCase
{
    public function testDoesEveryJobAndStopsOnSigterm(): void
    {
        $this->duePayment();
        $this->dueRefund();
        $this->dueEmail();
        $worker = new Process(['php', 'bin/console', 'app:worker:external', '--env=test']);
        $worker->start();

        $done = ['failed', 'sent', 'sent'];
        $deadline = microtime(true) + 30;
        while ($done !== $this->statuses() && $worker->isRunning() && microtime(true) < $deadline) {
            usleep(50_000);
        }
        self::assertSame($done, $this->statuses(), $worker->getErrorOutput());

        $signalled = microtime(true);
        $worker->signal(\SIGTERM);
        $worker->wait();

        self::assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
        self::assertLessThan(3, microtime(true) - $signalled);
    }

    public function testRoundsRunsEveryJobAndExits(): void
    {
        $this->duePayment();
        $this->dueRefund();
        $this->dueEmail();
        $worker = new Process(['php', 'bin/console', 'app:worker:external', '--rounds=1', '--env=test']);

        $worker->mustRun();

        self::assertSame(['failed', 'sent', 'sent'], $this->statuses());
    }

    private function duePayment(): void
    {
        $fixtures = new Fixtures($this->db);
        $accountId = $fixtures->account();
        $hold = static::getContainer()->get(HoldService::class)->startHold($accountId, $fixtures->distance($fixtures->event()))->hold;
        static::getContainer()->get(CheckoutService::class)->start($accountId, $hold->orderId, ParticipantDetails::fromArray(Fixtures::paymentBody()), 'key-1');
        $this->db->executeStatement(<<<'SQL'
            UPDATE payments
            SET next_check_at = created_at;
            SQL);
    }

    private function dueRefund(): void
    {
        $fixtures = new Fixtures($this->db);
        $payments = static::getContainer()->get(PaymentStore::class);
        $payment = $payments->start($fixtures->order($fixtures->account('refunded@example.com')), 5000, 'key-2');
        $payments->markPaid($payment->id);
        static::getContainer()->get(RefundService::class)->create($payment->id, 5000);
    }

    private function dueEmail(): void
    {
        static::getContainer()->get(Outbox::class)->queue('runner@example.com', 'You are in', 'See you there.');
    }

    /**
     * @return array{string, string, string} Of the payment to settle, the refund and the email.
     */
    private function statuses(): array
    {
        return [
            $this->db->fetchOne(<<<'SQL'
                SELECT
                    status
                FROM payments
                WHERE request_key = 'key-1';
                SQL),
            $this->db->fetchOne('SELECT status FROM refunds'),
            $this->db->fetchOne('SELECT status FROM outbox_emails'),
        ];
    }
}
