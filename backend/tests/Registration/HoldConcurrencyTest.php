<?php

namespace App\Tests\Registration;

use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;
use Symfony\Component\Process\Process;

/**
 * Real processes with their own database connections, like parallel requests.
 */
final class HoldConcurrencyTest extends DatabaseTestCase
{
    private Fixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new Fixtures($this->db);
    }

    public function testParallelRunnersNeverOversell(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 5);
        $processes = [];
        for ($i = 0; $i < 30; $i++) {
            $accountId = $this->fixtures->account("runner{$i}@example.com");
            $processes[] = new Process(['php', 'bin/console', 'app:hold:create', (string) $accountId, (string) $distanceId, '--env=test']);
        }

        $outcomes = $this->runTogether($processes);

        self::assertSame(['Created' => 5, 'SoldOut' => 25], [
            'Created' => $outcomes['Created'] ?? 0,
            'SoldOut' => $outcomes['SoldOut'] ?? 0,
        ]);
        $this->assertHeld($distanceId, 5);
    }

    public function testSameRunnerInParallelGetsOneHold(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 5);
        $accountId = $this->fixtures->account();
        $processes = [];
        for ($i = 0; $i < 10; $i++) {
            $processes[] = new Process(['php', 'bin/console', 'app:hold:create', (string) $accountId, (string) $distanceId, '--env=test']);
        }

        $outcomes = $this->runTogether($processes);

        self::assertSame(['Created' => 1, 'Existing' => 9], [
            'Created' => $outcomes['Created'] ?? 0,
            'Existing' => $outcomes['Existing'] ?? 0,
        ]);
        $this->assertHeld($distanceId, 1);
    }

    /**
     * Processes start one after another, so left alone they would mostly take turns.
     * This locks the orders table against inserts (reads still work), waits until
     * every process is stuck on its insert, then lets them all go at once.
     *
     * @param list<Process> $processes
     *
     * @return array<string, int> printed outcome => how many processes printed it
     */
    private function runTogether(array $processes): array
    {
        $this->db->beginTransaction();
        try {
            $this->db->executeStatement('LOCK TABLE orders IN EXCLUSIVE MODE');
            foreach ($processes as $process) {
                $process->start();
            }

            $deadline = microtime(true) + 30;
            do {
                usleep(50_000);
                // Inside a transaction Postgres caches these statistics, so drop the cache.
                $this->db->executeStatement('SELECT pg_stat_clear_snapshot()');
                $waiting = $this->db->fetchOne(
                    "SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock'",
                );
            } while ($waiting < \count($processes) && microtime(true) < $deadline);
        } finally {
            $this->db->rollBack();
        }

        foreach ($processes as $process) {
            $process->wait();
        }

        $errors = implode('', array_map(fn (Process $p) => $p->getErrorOutput(), $processes));
        self::assertSame(\count($processes), $waiting, 'Not every process reached the gate. '.$errors);

        return array_count_values(array_map(fn (Process $p) => trim($p->getOutput()), $processes));
    }

    private function assertHeld(int $distanceId, int $expected): void
    {
        self::assertSame($expected, $this->db->fetchOne("SELECT count(*) FROM hold WHERE status = 'active'"));
        self::assertSame($expected, $this->db->fetchOne('SELECT count(*) FROM orders'));
        self::assertSame($expected, $this->db->fetchOne('SELECT spots_taken FROM distance WHERE id = ?', [$distanceId]));
    }
}
