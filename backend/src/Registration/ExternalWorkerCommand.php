<?php

namespace App\Registration;

use App\Notifications\OutboxSender;
use App\Payments\RefundService;
use App\Shared\JobLoop;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The background worker for the jobs that call other systems. It is a process of its own, so
 * that a slow call can't delay hold expiry (D-20).
 */
#[AsCommand(name: 'app:worker:external', description: 'Settle payments, send refunds and send emails until stopped')]
final class ExternalWorkerCommand
{
    private const SETTLE_EVERY_SECONDS = 30;
    private const REFUND_EVERY_SECONDS = 30;
    private const EMAIL_EVERY_SECONDS = 5;

    public function __construct(
        private readonly PaymentSettler $settler,
        private readonly RefundService $refunds,
        private readonly OutboxSender $emails,
        private readonly JobLoop $loop,
    ) {
    }

    public function __invoke(
        OutputInterface $output,
        #[Option(description: 'Run every job this many times without waiting, print memory use, then exit')]
        int $rounds = 0,
    ): int {
        // A stop request is checked between payments, between refunds and between emails, so it
        // waits for one call at most. compose.yaml gives the process time for the slowest.
        return $this->loop->run([
            ['name' => 'settle payments', 'everySeconds' => self::SETTLE_EVERY_SECONDS, 'work' => fn () => $this->settler->settleDue($this->loop->stopping(...))],
            ['name' => 'send refunds', 'everySeconds' => self::REFUND_EVERY_SECONDS, 'work' => fn () => $this->refunds->sendDue($this->loop->stopping(...))],
            ['name' => 'send emails', 'everySeconds' => self::EMAIL_EVERY_SECONDS, 'work' => fn () => $this->emails->sendDue($this->loop->stopping(...))],
        ], $rounds, $output);
    }
}
