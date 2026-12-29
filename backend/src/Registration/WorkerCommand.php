<?php

namespace App\Registration;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Purpose: The background worker. Unlike a web request under PHP-FPM, which starts from a
 * clean slate every time, this process lives for days: objects and database connections
 * stay until we drop them, nothing catches an exception for us, and code changes only apply
 * after a restart.
 * Implements: D-8
 */
#[AsCommand(name: 'app:worker', description: 'Run the background jobs until stopped')]
final class WorkerCommand
{
    private const EXPIRE_EVERY_SECONDS = 10;
    private const CHECK_EVERY_SECONDS = 60;

    private bool $stopping = false;

    /**
     * Purpose: Receive the expirer, counter check, connection and logger.
     */
    public function __construct(
        private readonly HoldExpirer $expirer,
        private readonly CounterCheck $counterCheck,
        private readonly Connection $db,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Purpose: Run app:worker: expire holds every 10 seconds and check the counters every 60,
     * until SIGTERM or SIGINT.
     * Changes: As HoldExpirer::expireOverdue(); differences are only logged.
     * Implements: NFR-7
     *
     * @param OutputInterface $output Receives memory use when rounds is given.
     * @param int             $rounds If above 0, run every job this many times without waiting,
     *                                then exit.
     *
     * @return int Exit code 0.
     */
    public function __invoke(
        OutputInterface $output,
        #[Option(description: 'Run every job this many times without waiting, print memory use, then exit')]
        int $rounds = 0,
    ): int {
        if ($rounds > 0) {
            return $this->runRounds($rounds, $output);
        }

        // Like CancellationToken: the handler only sets a flag, and the loop looks at
        // it between jobs and between holds, so a transaction is never cut off half way.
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

    /**
     * Purpose: The loop above without its waiting, to check that a long-lived process doesn't grow.
     */
    private function runRounds(int $rounds, OutputInterface $output): int
    {
        for ($round = 1; $round <= $rounds; ++$round) {
            $this->run('expire holds', $this->expireHolds(...));
            $this->run('check the counter', $this->checkCounter(...));

            if (0 === $round % 100) {
                gc_collect_cycles(); // so only what is still referenced is counted
                $output->writeln(sprintf('round %d memory %d', $round, memory_get_usage()));
            }
        }

        return Command::SUCCESS;
    }

    /**
     * Purpose: Run one job, so that its failure is logged and the worker carries on.
     */
    private function run(string $job, \Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->logger->error('Worker job failed', ['job' => $job, 'exception' => $e]);
        } finally {
            // DBAL only notices a dead connection when a query on it fails, then reconnects
            // for the next one. Closing after each job means that a connection which died
            // between jobs costs no failed job first.
            $this->db->close();
        }
    }

    private function expireHolds(): void
    {
        // A large backlog takes a while, so a stop request is checked between holds.
        $expired = $this->expirer->expireOverdue(shouldStop: fn (): bool => $this->stopping);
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
