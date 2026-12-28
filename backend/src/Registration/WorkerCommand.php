<?php

namespace App\Registration;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;

/**
 * The background worker. Unlike a web request under PHP-FPM, which starts from a clean
 * slate every time, this process lives for days: objects and database connections stay
 * until we drop them, nothing catches an exception for us, and code changes only apply
 * after a restart.
 */
#[AsCommand(name: 'app:worker', description: 'Run the background jobs until stopped')]
final class WorkerCommand
{
    private const EXPIRE_EVERY_SECONDS = 10;
    private const CHECK_EVERY_SECONDS = 60;

    private bool $stopping = false;

    public function __construct(
        private readonly HoldExpirer $expirer,
        private readonly CounterCheck $counterCheck,
        private readonly Connection $db,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(): int
    {
        // Like CancellationToken: the handler only sets a flag, and the loop looks at
        // it between jobs, so a job is never cut off half way.
        pcntl_async_signals(true);
        $stop = function (): void {
            $this->stopping = true;
        };
        pcntl_signal(\SIGTERM, $stop);
        pcntl_signal(\SIGINT, $stop); // Ctrl+C when run by hand

        $this->logger->info('Worker started');

        $nextExpiry = $nextCheck = 0;
        while (!$this->stopping) {
            if (time() >= $nextExpiry) {
                $this->run('expire holds', $this->expireHolds(...));
                $nextExpiry = time() + self::EXPIRE_EVERY_SECONDS;
            }
            if (!$this->stopping && time() >= $nextCheck) {
                $this->run('check the counter', $this->checkCounter(...));
                $nextCheck = time() + self::CHECK_EVERY_SECONDS;
            }
            if (!$this->stopping) {
                // Short naps: a signal that lands just before one is noticed within a second.
                sleep(1);
            }
        }

        $this->logger->info('Worker stopped');

        return Command::SUCCESS;
    }

    private function run(string $job, \Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->logger->error('Worker job failed', ['job' => $job, 'exception' => $e]);
        } finally {
            // DBAL doesn't notice a dead connection or replace it. Closing after each job
            // means the next one connects afresh, so a database restart needs no handling.
            $this->db->close();
        }
    }

    private function expireHolds(): void
    {
        $expired = $this->expirer->expireOverdue();
        if ($expired > 0) {
            $this->logger->info('Expired holds', ['count' => $expired]);
        }
    }

    private function checkCounter(): void
    {
        foreach ($this->counterCheck->differences() as $difference) {
            $this->logger->error('Counter differs from the holds', [
                'distance_id' => $difference->distanceId,
                'counter' => $difference->counter,
                'actual' => $difference->actual,
            ]);
        }
    }
}
