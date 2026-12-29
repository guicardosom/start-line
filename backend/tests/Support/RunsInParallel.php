<?php

namespace App\Tests\Support;

use Symfony\Component\Process\Process;

/**
 * Makes separate processes meet at the database at the same moment. A trait is copied
 * into the class that uses it, a bit like a C# default interface method that can reach
 * the class's fields. It needs a DatabaseTestCase.
 */
trait RunsInParallel
{
    /**
     * Returns once this many processes are waiting for a lock. Call inside the gate's transaction.
     */
    private function waitForBlocked(int $count, Process ...$processes): void
    {
        $deadline = microtime(true) + 30;
        do {
            usleep(50_000);
            // Inside a transaction Postgres caches these statistics, so drop the cache.
            $this->db->executeStatement('SELECT pg_stat_clear_snapshot()');
            $waiting = $this->db->fetchOne(
                <<<'SQL'
                    SELECT
                        count(*)
                    FROM pg_stat_activity
                    WHERE datname = current_database()
                        AND wait_event_type = 'Lock';
                    SQL,
            );
        } while ($waiting < $count && microtime(true) < $deadline);

        $errors = implode('', array_map(fn (Process $p) => $p->getErrorOutput(), $processes));
        self::assertSame($count, $waiting, 'Not every process reached the gate. '.$errors);
    }

    /**
     * Processes start one after another, so left alone they would mostly take turns.
     * This locks a table against writes (reads still work), waits until
     * every process is stuck on its first write to it, then lets them all go at once.
     *
     * @param list<Process> $processes
     *
     * @return array<string, int> printed outcome => how many processes printed it
     */
    private function runTogether(array $processes, string $table = 'orders'): array
    {
        $this->db->beginTransaction();
        try {
            $this->db->executeStatement('LOCK TABLE '.$this->db->quoteSingleIdentifier($table).' IN EXCLUSIVE MODE');
            foreach ($processes as $process) {
                $process->start();
            }

            $this->waitForBlocked(\count($processes), ...$processes);
        } finally {
            $this->db->rollBack();
        }

        foreach ($processes as $process) {
            $process->wait();
        }

        return array_count_values(array_map(fn (Process $p) => trim($p->getOutput()), $processes));
    }
}
