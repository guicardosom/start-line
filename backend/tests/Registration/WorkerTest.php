<?php

namespace App\Tests\Registration;

use App\Events\EventCatalog;
use App\Events\SpotCounter;
use App\Registration\CounterCheck;
use App\Registration\CounterDifference;
use App\Registration\HoldExpirer;
use App\Registration\HoldService;
use App\Registration\ReleaseOutcome;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

final class WorkerTest extends DatabaseTestCase
{
    private Fixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new Fixtures($this->db);
    }

    public function testExpiresOnlyOverdueHolds(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $this->overdue($this->hold($distanceId, 'a@example.com'), 2);
        $this->overdue($this->hold($distanceId, 'b@example.com'), 1);
        $current = $this->hold($distanceId, 'c@example.com');

        self::assertSame(2, $this->expirer()->expireOverdue());

        self::assertSame(1, $this->spotsTaken($distanceId));
        self::assertSame('active', $this->holdStatus($current));
    }

    public function testOneFailureDoesNotStopTheRest(): void
    {
        $eventId = $this->fixtures->event();
        $broken = $this->fixtures->distance($eventId);
        $healthy = $this->fixtures->distance($eventId);
        $first = $this->hold($broken, 'a@example.com');
        $second = $this->hold($healthy, 'b@example.com');
        // The broken one is older, so it is tried first.
        $this->overdue($first, 2);
        $this->overdue($second, 1);
        $this->db->executeStatement('UPDATE distance SET spots_taken = 0 WHERE id = ?', [$broken]);

        self::assertSame(1, $this->expirer()->expireOverdue());

        // Its whole transaction rolled back, so it is tried again next time.
        self::assertSame('active', $this->holdStatus($first));
        self::assertSame('expired', $this->holdStatus($second));
        $log = static::getContainer()->get('monolog.handler.test');
        self::assertTrue($log->hasErrorThatContains('Could not expire a hold'));
    }

    public function testCounterCheckFindsDrift(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $this->hold($distanceId, 'a@example.com');
        $this->db->executeStatement('UPDATE distance SET spots_taken = spots_taken + 1 WHERE id = ?', [$distanceId]);

        self::assertEquals([new CounterDifference($distanceId, 2, 1)], $this->counterCheck()->differences());
    }

    public function testCounterCheckIsCleanAfterHoldAndExpiry(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $holds = static::getContainer()->get(HoldService::class);
        $this->overdue($this->hold($distanceId, 'a@example.com'), 1);
        $this->hold($distanceId, 'b@example.com');
        // A released hold doesn't count either.
        $accountId = $this->fixtures->account('c@example.com');
        $holds->release($accountId, $holds->startHold($accountId, $distanceId)->hold->holdId);

        $this->expirer()->expireOverdue();

        self::assertSame([], $this->counterCheck()->differences());
    }

    public function testCounterCheckCommandExitsWithOneOnDrift(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $command = new CommandTester((new Application(static::$kernel))->find('app:counter:check'));

        self::assertSame(0, $command->execute([]));

        $this->db->executeStatement('UPDATE distance SET spots_taken = 1 WHERE id = ?', [$distanceId]);

        self::assertSame(1, $command->execute([]));
        self::assertStringContainsString("Distance {$distanceId}: counter 1, actual 0", $command->getDisplay());
    }

    public function testWorkerExpiresHoldsAndStopsOnSigterm(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $holdId = $this->hold($distanceId, 'a@example.com');
        $this->overdue($holdId, 1);
        $worker = new Process(['php', 'bin/console', 'app:worker', '--env=test']);
        $worker->start();

        $deadline = microtime(true) + 30;
        while ('active' === $this->holdStatus($holdId) && $worker->isRunning() && microtime(true) < $deadline) {
            usleep(50_000);
        }
        self::assertSame('expired', $this->holdStatus($holdId), $worker->getErrorOutput());

        $signalled = microtime(true);
        $worker->signal(\SIGTERM);
        $worker->wait();

        self::assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
        self::assertLessThan(3, microtime(true) - $signalled);
    }

    /**
     * The test environment isn't how the worker runs, so this starts it as compose
     * does (dev, debug on), only pointed at the test database.
     */
    public function testWorkerMemoryStaysFlat(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $holdId = $this->hold($distanceId, 'a@example.com');
        $this->overdue($holdId, 1);
        $testUrl = preg_replace('~/app(?=\?|$)~', '/app_test', $_SERVER['DATABASE_URL']);
        $worker = new Process(['php', 'bin/console', 'app:worker', '--rounds=600'], env: [
            'APP_ENV' => 'dev',
            'APP_DEBUG' => '1',
            'DATABASE_URL' => $testUrl,
            // Without this, the child's .env files would replace the values above.
            'SYMFONY_DOTENV_VARS' => false,
        ]);

        $worker->mustRun();

        // Proof that it worked on the test database and not the development one.
        self::assertSame('expired', $this->holdStatus($holdId));
        preg_match_all('~round (\d+) memory (\d+)~', $worker->getOutput(), $matches);
        $memory = array_combine($matches[1], array_map(intval(...), $matches[2]));
        // The first rounds still load classes, so the comparison starts at 100.
        self::assertLessThan(256 * 1024, $memory[600] - $memory[100], $worker->getOutput());
    }

    /**
     * The release got there first: the expiry that follows must change nothing.
     */
    public function testExpiryAfterReleaseReturnsNothing(): void
    {
        [$distanceId, $accountId, $holdId, $expiresAt] = $this->holdAmongOthers();

        self::assertSame(ReleaseOutcome::Released, $this->holdsAt($expiresAt->modify('-1 second'))->release($accountId, $holdId));
        self::assertFalse($this->expirerAt($expiresAt->modify('+1 second'))->expire($holdId));

        self::assertSame('released', $this->holdStatus($holdId));
        self::assertSame(3, $this->spotsTaken($distanceId));
    }

    /**
     * The expiry got there first. The release's clock was read just before the hold
     * ran out, so only the status check can stop it.
     */
    public function testReleaseAfterExpiryReturnsNothing(): void
    {
        [$distanceId, $accountId, $holdId, $expiresAt] = $this->holdAmongOthers();

        self::assertTrue($this->expirerAt($expiresAt->modify('+1 second'))->expire($holdId));
        self::assertSame(ReleaseOutcome::NotActive, $this->holdsAt($expiresAt->modify('-1 second'))->release($accountId, $holdId));

        self::assertSame('expired', $this->holdStatus($holdId));
        self::assertSame(3, $this->spotsTaken($distanceId));
    }

    /**
     * Three other runners' holds too, so returning a spot twice would show in the count.
     *
     * @return array{int, int, int, \DateTimeImmutable} distance, account, hold, expiry
     */
    private function holdAmongOthers(): array
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        for ($i = 0; $i < 3; ++$i) {
            $this->hold($distanceId, "other{$i}@example.com");
        }
        $accountId = $this->fixtures->account();
        $hold = static::getContainer()->get(HoldService::class)->startHold($accountId, $distanceId)->hold;

        return [$distanceId, $accountId, $hold->holdId, $hold->expiresAt];
    }

    private function expirerAt(\DateTimeImmutable $now): HoldExpirer
    {
        return new HoldExpirer($this->db, new SpotCounter($this->db), new MockClock($now), new NullLogger());
    }

    private function holdsAt(\DateTimeImmutable $now): HoldService
    {
        return new HoldService(
            $this->db,
            static::getContainer()->get(EventCatalog::class),
            new SpotCounter($this->db),
            $this->expirerAt($now),
            new MockClock($now),
        );
    }

    private function hold(int $distanceId, string $email): int
    {
        return static::getContainer()->get(HoldService::class)
            ->startHold($this->fixtures->account($email), $distanceId)->hold->holdId;
    }

    private function overdue(int $holdId, int $minutes): void
    {
        $this->db->executeStatement(
            'UPDATE hold SET expires_at = ? WHERE id = ?',
            [(new \DateTimeImmutable("-{$minutes} minutes"))->format(\DATE_ATOM), $holdId],
        );
    }

    private function holdStatus(int $holdId): string
    {
        return $this->db->fetchOne('SELECT status FROM hold WHERE id = ?', [$holdId]);
    }

    private function spotsTaken(int $distanceId): int
    {
        return $this->db->fetchOne('SELECT spots_taken FROM distance WHERE id = ?', [$distanceId]);
    }

    private function expirer(): HoldExpirer
    {
        return static::getContainer()->get(HoldExpirer::class);
    }

    private function counterCheck(): CounterCheck
    {
        return static::getContainer()->get(CounterCheck::class);
    }
}
