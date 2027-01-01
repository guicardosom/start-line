<?php

namespace App\Shared;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs the jobs of a background worker, one at a time, until the process is asked to stop
 * (D-8, D-20).
 *
 * Unlike a web request under PHP-FPM, which starts from a clean slate every time, a worker
 * lives for days: objects and database connections stay until we drop them, nothing catches
 * an exception for us, and code changes only apply after a restart.
 */
final class JobLoop
{
    private bool $stopping = false;

    public function __construct(
        private readonly Connection $db,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Runs each job at its interval, in the given order, until SIGTERM or SIGINT.
     *
     * A job that throws is logged and runs again at its next turn.
     *
     * @param list<array{name: string, everySeconds: int, work: \Closure(): void}> $jobs
     * @param int $rounds Above 0: run every job this many times without waiting, print memory
     *                    use, then return.
     *
     * @return int The exit code for the command.
     */
    public function run(array $jobs, int $rounds, OutputInterface $output): int
    {
        if ($rounds > 0) {
            return $this->runRounds($jobs, $rounds, $output);
        }

        // Like CancellationToken: the handler only sets a flag, and the loop looks at it
        // between jobs. A long job asks stopping() itself, so a transaction is never cut off
        // half way.
        pcntl_async_signals(true);
        $stop = function (): void {
            $this->stopping = true;
        };
        pcntl_signal(\SIGTERM, $stop);
        pcntl_signal(\SIGINT, $stop); // Ctrl+C when run by hand

        $this->logger->info('Worker started');

        // Job index => the time of its next turn. 0 makes every job run at once.
        $next = array_fill(0, \count($jobs), 0);
        while (!$this->stopping) {
            foreach ($jobs as $i => $job) {
                if (!$this->stopping && time() >= $next[$i]) {
                    $this->runJob($job);
                    $next[$i] = time() + $job['everySeconds'];
                }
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
     * True once the process was asked to stop. For jobs that handle many items.
     */
    public function stopping(): bool
    {
        return $this->stopping;
    }

    /**
     * The loop without its waiting, to check that a long-lived process doesn't grow.
     *
     * @param list<array{name: string, everySeconds: int, work: \Closure(): void}> $jobs
     */
    private function runRounds(array $jobs, int $rounds, OutputInterface $output): int
    {
        for ($round = 1; $round <= $rounds; ++$round) {
            foreach ($jobs as $job) {
                $this->runJob($job);
            }

            if (0 === $round % 100) {
                gc_collect_cycles(); // so only what is still referenced is counted
                $output->writeln(sprintf('round %d memory %d', $round, memory_get_usage()));
            }
        }

        return Command::SUCCESS;
    }

    /**
     * @param array{name: string, everySeconds: int, work: \Closure(): void} $job
     */
    private function runJob(array $job): void
    {
        try {
            $job['work']();
        } catch (\Throwable $e) {
            $this->logger->error('Worker job failed', ['job' => $job['name'], 'exception' => $e]);
        } finally {
            // DBAL only notices a dead connection when a query on it fails, then reconnects
            // for the next one. Closing after each job means that a connection which died
            // between jobs costs no failed job first.
            $this->db->close();
        }
    }
}
