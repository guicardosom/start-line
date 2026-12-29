<?php

namespace App\Tests\Registration;

use App\Registration\HoldService;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;
use Symfony\Component\Process\Process;

/**
 * Purpose: Tests holds, releases and expiry running at once in separate processes.
 *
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

    public function testParallelReleasesReturnTheSpotOnce(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 5);
        $holds = static::getContainer()->get(HoldService::class);
        // Other runners' holds, so returning the spot twice would show in the count.
        for ($i = 0; $i < 3; $i++) {
            $holds->startHold($this->fixtures->account("other{$i}@example.com"), $distanceId);
        }
        $accountId = $this->fixtures->account();
        $holdId = $holds->startHold($accountId, $distanceId)->hold->holdId;
        $processes = [];
        for ($i = 0; $i < 10; $i++) {
            $processes[] = new Process(['php', 'bin/console', 'app:hold:release', (string) $accountId, (string) $holdId, '--env=test']);
        }

        $outcomes = $this->runTogether($processes, 'holds');

        self::assertSame(['Released' => 1, 'NotActive' => 9], [
            'Released' => $outcomes['Released'] ?? 0,
            'NotActive' => $outcomes['NotActive'] ?? 0,
        ]);
        $this->assertSpots($distanceId, 3);
    }

    /**
     * A release refuses an overdue hold, so the two can only meet around the expiry
     * instant: the release reads its clock just before, is held up on the row, and
     * the expiry starts just after.
     */
    public function testReleaseRacingExpiryReturnsTheSpotOnce(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 5);
        $holds = static::getContainer()->get(HoldService::class);
        for ($i = 0; $i < 3; $i++) {
            $holds->startHold($this->fixtures->account("other{$i}@example.com"), $distanceId);
        }
        $accountId = $this->fixtures->account();
        $holdId = $holds->startHold($accountId, $distanceId)->hold->holdId;
        $expiresAt = new \DateTimeImmutable('+5 seconds');
        $this->db->executeStatement(<<<'SQL'
            UPDATE holds
            SET expires_at = :expires_at
            WHERE id = :id;
            SQL, ['expires_at' => $expiresAt->format('Y-m-d\TH:i:s.uP'), 'id' => $holdId]);

        $release = new Process(['php', 'bin/console', 'app:hold:release', (string) $accountId, (string) $holdId, '--env=test']);
        $expiry = new Process(['php', 'bin/console', 'app:hold:expire-overdue', '--env=test']);

        $this->db->beginTransaction();
        try {
            // The gate: both can still read the hold, but neither can update it.
            $this->db->fetchOne(<<<'SQL'
                SELECT
                    id
                FROM holds
                WHERE id = :id
                FOR UPDATE;
                SQL, ['id' => $holdId]);

            $release->start();
            $this->waitForBlocked(1, $release);
            self::assertLessThan($expiresAt, new \DateTimeImmutable(), 'The release reached the row too late.');

            time_sleep_until((float) $expiresAt->format('U.u') + 0.1);
            $expiry->start();
            $this->waitForBlocked(2, $expiry);
        } finally {
            $this->db->rollBack();
        }
        $release->wait();
        $expiry->wait();

        // The release was first in the queue for the row, so it wins; the expiry gets nothing.
        self::assertSame(['Released', '0'], [trim($release->getOutput()), trim($expiry->getOutput())], $release->getErrorOutput().$expiry->getErrorOutput());
        self::assertSame('released', $this->db->fetchOne(<<<'SQL'
            SELECT
                status
            FROM holds
            WHERE id = :id;
            SQL, ['id' => $holdId]));
        $this->assertSpots($distanceId, 3);
    }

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

    private function assertSpots(int $distanceId, int $expected): void
    {
        self::assertSame($expected, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM holds
            WHERE status = 'active';
            SQL));
        self::assertSame($expected, $this->db->fetchOne(<<<'SQL'
            SELECT
                spots_taken
            FROM distances
            WHERE id = :id;
            SQL, ['id' => $distanceId]));
    }

    private function assertHeld(int $distanceId, int $expected): void
    {
        self::assertSame($expected, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM holds
            WHERE status = 'active';
            SQL));
        self::assertSame($expected, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM orders;
            SQL));
        self::assertSame($expected, $this->db->fetchOne(<<<'SQL'
            SELECT
                spots_taken
            FROM distances
            WHERE id = :id;
            SQL, ['id' => $distanceId]));
    }
}
