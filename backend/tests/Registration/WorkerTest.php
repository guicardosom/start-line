<?php

namespace App\Tests\Registration;

use App\Events\EventCatalog;
use App\Events\SpotCounter;
use App\Notifications\Outbox;
use App\Payments\PaymentStore;
use App\Payments\RefundService;
use App\Registration\CounterCheck;
use App\Registration\CounterDifference;
use App\Registration\HoldExpirer;
use App\Registration\HoldService;
use App\Registration\ReleaseOutcome;
use App\Registration\WorkerCommand;
use App\Shared\JobLoop;
use App\Shared\RequestIdSubscriber;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\FakePaymentProvider;
use App\Tests\Support\Fixtures;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Output\NullOutput;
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
        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET spots_taken = 0
            WHERE id = :id;
            SQL, ['id' => $broken]);

        self::assertSame(1, $this->expirer()->expireOverdue());

        // Its whole transaction rolled back, so it is tried again next time.
        self::assertSame('active', $this->holdStatus($first));
        self::assertSame('expired', $this->holdStatus($second));
        $log = static::getContainer()->get('monolog.handler.test');
        self::assertTrue($log->hasErrorThatContains('Could not expire a hold'));
    }

    public function testOneRoundExpiresMoreThanABatchDespiteAFailingHold(): void
    {
        $eventId = $this->fixtures->event();
        $broken = $this->fixtures->distance($eventId);
        $healthy = $this->fixtures->distance($eventId, capacity: 1000);
        $failing = $this->hold($broken, 'a@example.com');
        $this->overdue($failing, 2); // the oldest, so it is tried first
        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET spots_taken = 0
            WHERE id = :id;
            SQL, ['id' => $broken]);
        $this->overdueHolds($healthy, 600);

        self::assertSame(600, $this->expirer()->expireOverdue());

        self::assertSame(0, $this->spotsTaken($healthy));
        self::assertSame('active', $this->holdStatus($failing));
    }

    public function testMoreFailingHoldsThanABatchDoNotBlockNewerOnes(): void
    {
        $eventId = $this->fixtures->event();
        $broken = $this->fixtures->distance($eventId);
        $healthy = $this->fixtures->distance($eventId);
        $this->overdueHolds($broken, 5); // all with the same expiry time
        self::assertSame(1, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(DISTINCT expires_at)
            FROM holds;
            SQL));
        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET spots_taken = 0
            WHERE id = :id;
            SQL, ['id' => $broken]);
        $newer = $this->hold($healthy, 'a@example.com');
        $this->overdue($newer, 0);

        self::assertSame(1, $this->expirer()->expireOverdue(batchSize: 2));

        self::assertSame('expired', $this->holdStatus($newer));
        $log = static::getContainer()->get('monolog.handler.test');
        $errors = array_filter($log->getRecords(), fn ($record) => 'Could not expire a hold' === $record->message);
        self::assertCount(5, $errors, 'each failing hold is tried once a round');
    }

    public function testARoundEndsWhileHoldsKeepFallingDue(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 100);
        $this->overdueHolds($distanceId, 3);
        $added = 0;
        // Runs before each hold, so a new one falls due as fast as they are expired.
        // It stops at 20 so that a round that never ends fails instead of hanging.
        $addAnother = function () use ($distanceId, &$added): bool {
            if ($added < 20) {
                $this->overdueHolds($distanceId, 1, age: '0 seconds', first: 100 + $added++);
            }

            return false;
        };

        self::assertSame(3, $this->expirer()->expireOverdue(batchSize: 1, shouldStop: $addAnother));
    }

    public function testARoundStopsBetweenHoldsWhenAsked(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $this->overdueHolds($distanceId, 5);
        $asked = 0;

        $expired = $this->expirer()->expireOverdue(shouldStop: function () use (&$asked): bool {
            return ++$asked > 2;
        });

        self::assertSame(2, $expired);
        self::assertSame(3, $this->spotsTaken($distanceId));
    }

    public function testALostDatabaseEndsTheRoundInsteadOfFailingEveryHold(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $this->overdueHolds($distanceId, 5);
        // A connection that stops working at the first hold and stays that way.
        $db = new class($this->db->getParams(), $this->db->getDriver()) extends Connection {
            public int $transactions = 0;

            public function beginTransaction(): void
            {
                ++$this->transactions;

                throw new \RuntimeException('connection lost');
            }

            public function fetchOne(string $query, array $params = [], array $types = []): mixed
            {
                throw new \RuntimeException('still lost');
            }
        };
        $log = new TestHandler();
        $expirer = new HoldExpirer($db, new SpotCounter($db), new NativeClock(), new Logger('test', [$log]));

        try {
            $expirer->expireOverdue();
            self::fail('The round should have ended with an error.');
        } catch (\RuntimeException $e) {
            self::assertSame('still lost', $e->getMessage());
        }

        self::assertSame(1, $db->transactions);
        // Only the hold it was on, with what went wrong there.
        self::assertCount(1, $log->getRecords());
        self::assertSame('connection lost', $log->getRecords()[0]->context['exception']->getMessage());
    }

    public function testAJobThatThrowsDoesNotStopTheOtherJobsOrTheNextRound(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $holdId = $this->hold($distanceId, 'a@example.com');
        $this->overdue($holdId, 1);
        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET spots_taken = 2
            WHERE id = :id;
            SQL, ['id' => $distanceId]);
        $log = new TestHandler();
        // The expiry job reads the clock first, so this makes its first run throw.
        $worker = $this->worker($this->ownConnection(), $log, function (): void {
            throw new \RuntimeException('made to fail');
        });

        $worker(new NullOutput(), rounds: 2);

        self::assertTrue($log->hasErrorThatContains('Worker job failed'));
        self::assertTrue($log->hasErrorThatContains('Counter differs'), 'the other job did not run');
        self::assertSame('expired', $this->holdStatus($holdId), 'the next round did not run');
    }

    /**
     * Killed between two rounds, as by a database restart.
     */
    public function testTheNextRoundSucceedsAfterTheConnectionIsKilled(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $first = $this->hold($distanceId, 'a@example.com');
        $this->overdue($first, 1);
        $workerDb = $this->ownConnection();
        $log = new TestHandler();
        $backend = null;
        $worker = $this->worker($workerDb, $log, function () use ($workerDb, &$backend): void {
            $backend = $workerDb->fetchOne('SELECT pg_backend_pid()');
        });

        $worker(new NullOutput(), rounds: 1);
        self::assertSame('expired', $this->holdStatus($first));

        // Waits up to 5 seconds for it to be gone. If the worker already closed it, this
        // does nothing.
        $this->db->fetchOne('SELECT pg_terminate_backend(:pid, 5000)', ['pid' => $backend]);
        $second = $this->hold($distanceId, 'b@example.com');
        $this->overdue($second, 1);

        $worker(new NullOutput(), rounds: 1);

        self::assertSame('expired', $this->holdStatus($second));
        self::assertFalse($log->hasErrorRecords(), 'a job failed after the kill');
    }

    /**
     * Killed while a job is using it: that job fails, the next round doesn't. This
     * exercises DBAL's own recovery (it drops a connection it sees is lost), not our
     * code: it passes without the close() after each job.
     */
    public function testTheNextRoundSucceedsAfterTheConnectionIsKilledDuringAJob(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $holdId = $this->hold($distanceId, 'a@example.com');
        $this->overdue($holdId, 1);
        $workerDb = $this->ownConnection();
        $log = new TestHandler();
        $worker = $this->worker($workerDb, $log, function () use ($workerDb): void {
            $this->db->fetchOne('SELECT pg_terminate_backend(:pid, 5000)', ['pid' => $workerDb->fetchOne('SELECT pg_backend_pid()')]);
        });

        $worker(new NullOutput(), rounds: 1);
        self::assertTrue($log->hasErrorThatContains('Worker job failed'));
        self::assertSame('active', $this->holdStatus($holdId));

        $worker(new NullOutput(), rounds: 1);
        self::assertSame('expired', $this->holdStatus($holdId));
    }

    public function testReportsTheWorkThatIsWaiting(): void
    {
        $log = new TestHandler();
        $db = $this->ownConnection();

        $this->worker($db, $log)(new NullOutput(), rounds: 1);

        self::assertSame([
            'pending_payments' => 0,
            'oldest_pending_payment_seconds' => null,
            'pending_refunds' => 0,
            'oldest_pending_refund_seconds' => null,
            'refused_refunds' => 0,
            'oldest_refused_refund_seconds' => null,
            'unsent_emails' => 0,
            'oldest_unsent_email_seconds' => null,
            'refused_emails' => 0,
            'oldest_refused_email_seconds' => null,
        ], $this->waitingWork($log));

        $this->makeWorkWait();
        $log->clear();

        $this->worker($db, $log)(new NullOutput(), rounds: 1);

        $waiting = $this->waitingWork($log);
        self::assertSame(
            [2, 1, 2, 3, 2],
            [$waiting['pending_payments'], $waiting['pending_refunds'], $waiting['refused_refunds'], $waiting['unsent_emails'], $waiting['refused_emails']],
        );
        // The test itself may take a few seconds.
        self::assertEqualsWithDelta(300, $waiting['oldest_pending_payment_seconds'], 5);
        self::assertEqualsWithDelta(200, $waiting['oldest_pending_refund_seconds'], 5);
        self::assertEqualsWithDelta(400, $waiting['oldest_refused_refund_seconds'], 5);
        self::assertEqualsWithDelta(100, $waiting['oldest_unsent_email_seconds'], 5);
        self::assertEqualsWithDelta(500, $waiting['oldest_refused_email_seconds'], 5);
    }

    public function testCounterCheckFindsDrift(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $this->hold($distanceId, 'a@example.com');
        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET spots_taken = spots_taken + 1
            WHERE id = :id;
            SQL, ['id' => $distanceId]);

        self::assertEquals([new CounterDifference($distanceId, 2, 1)], $this->counterCheck()->differences());
    }

    public function testCounterCheckIsNotFooledByAHoldMadeWhileItRuns(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $this->hold($distanceId, 'a@example.com');
        // Commits a second hold, on the test's connection, after the check has read the
        // counters and just before it counts the holds.
        $db = new class($this->db->getParams(), $this->db->getDriver()) extends Connection {
            public ?\Closure $beforeCountingHolds = null;

            public function fetchAllKeyValue(string $query, array $params = [], array $types = []): array
            {
                if (str_contains($query, 'FROM holds')) {
                    ($this->beforeCountingHolds)();
                }

                return parent::fetchAllKeyValue($query, $params, $types);
            }
        };
        $added = 0;
        $db->beforeCountingHolds = function () use ($distanceId, &$added): void {
            $this->hold($distanceId, 'b@example.com');
            ++$added;
        };

        $differences = (new CounterCheck($db, new SpotCounter($db)))->differences();

        self::assertSame(1, $added, 'no hold was made during the check');
        self::assertSame([], $differences);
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

        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET spots_taken = 1
            WHERE id = :id;
            SQL, ['id' => $distanceId]);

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

    public function testSigtermStopsTheWorkerInTheMiddleOfALargeBacklog(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 5000);
        $this->overdueHolds($distanceId, 5000);
        $worker = new Process(['php', 'bin/console', 'app:worker', '--env=test']);
        $worker->start();

        $deadline = microtime(true) + 30;
        while (5000 === $this->spotsTaken($distanceId) && $worker->isRunning() && microtime(true) < $deadline) {
            usleep(10_000);
        }
        $signalled = microtime(true);
        $worker->signal(\SIGTERM);
        $worker->wait();

        self::assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
        self::assertLessThan(3, microtime(true) - $signalled);
        self::assertGreaterThan(0, $this->spotsTaken($distanceId), 'it finished the backlog before stopping');
        self::assertLessThan(5000, $this->spotsTaken($distanceId));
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
        $testUrl = self::urlForDatabase($_SERVER['DATABASE_URL'], $this->db->getDatabase());
        // The child must never be able to reach the development data.
        self::assertStringEndsWith('_test', self::databaseOf($testUrl));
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

    public function testTheChildWorkersUrlNamesTheTestDatabaseWhateverDevelopmentUses(): void
    {
        foreach (['app', 'myapp', 'app_dev'] as $development) {
            self::assertSame(
                'postgresql://u:p@db:5432/app_test?serverVersion=18',
                self::urlForDatabase("postgresql://u:p@db:5432/{$development}?serverVersion=18", 'app_test'),
            );
        }

        // DBAL lets a "dbname" option win over the path, wherever it is in the query.
        foreach (['?dbname=myapp', '?serverVersion=18&dbname=myapp', '?dbname=myapp&serverVersion=18', '?dbname=a&dbname=b'] as $query) {
            $url = self::urlForDatabase('postgresql://u:p@db:5432/app'.$query, 'app_test');

            self::assertSame('app_test', self::databaseOf($url), $query);
        }
    }

    private static function urlForDatabase(string $url, string $database): string
    {
        // The path is the database name, whatever it was. A "dbname" option would override it,
        // so that goes; the rest of the query string stays.
        $url = preg_replace('~^([^:]+://[^/]+/)[^?]*~', '${1}'.$database, $url);

        return preg_replace(['~(?<=[?&])dbname=[^&]*&?~', '~[?&]$~'], '', $url);
    }

    /**
     * The database DBAL would connect to.
     */
    private static function databaseOf(string $url): string
    {
        return (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url)['dbname'];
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
            static::getContainer()->get(PaymentStore::class),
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
            <<<'SQL'
                UPDATE holds
                SET expires_at = :expires_at
                WHERE id = :id;
                SQL,
            ['expires_at' => (new \DateTimeImmutable("-{$minutes} minutes"))->format(\DATE_ATOM), 'id' => $holdId],
        );
    }

    /**
     * Many overdue holds in one statement, each with its own account, since an
     * account can have only one active hold. now() is fixed for a statement, so one
     * call's holds expire at the same instant and a later call's after them.
     */
    private function overdueHolds(int $distanceId, int $count, string $age = '1 minute', int $first = 1): void
    {
        $this->db->executeStatement(
            <<<'SQL'
            WITH a AS (
                INSERT INTO accounts (email, password_hash, role)
                SELECT
                    'bulk-' || CAST(:distance AS int) || '-' || n || '@example.com',
                    'not-a-real-hash',
                    'runner'
                FROM generate_series(CAST(:first AS int), CAST(:last AS int)) AS n
                RETURNING id
            ), o AS (
                INSERT INTO orders (account_id, price_cents, status, created_at)
                SELECT
                    id,
                    5000,
                    'open',
                    now()
                FROM a
                RETURNING id, account_id
            )
            INSERT INTO holds (order_id, account_id, distance_id, status, expires_at)
            SELECT
                id,
                account_id,
                :distance,
                'active',
                now() - CAST(:age AS interval)
            FROM o;
            SQL,
            ['distance' => $distanceId, 'first' => $first, 'last' => $first + $count - 1, 'age' => $age],
        );
        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET spots_taken = spots_taken + :count
            WHERE id = :id;
            SQL, ['count' => $count, 'id' => $distanceId]);
    }

    /**
     * Two pending payments, one pending refund, two refused refunds and three unsent emails,
     * next to finished ones that are older. The oldest of each has waited 300, 200, 400 and 100
     * seconds.
     */
    private function makeWorkWait(): void
    {
        foreach (['pending' => 300, 'paid' => 900, 'failed' => 900] as $status => $age) {
            $this->payment($status, $age);
        }
        $this->payment('pending', 10);
        $refunds = static::getContainer()->get(RefundService::class);
        $refunds->create($this->payment('paid', 900), 5000);
        $refunds->sendDue();
        $refunds->create($this->payment('paid', 900), 5000);
        $refunds->create($this->payment('paid', 900), 5000);
        $this->db->executeStatement(<<<'SQL'
            UPDATE refunds
            SET status = 'refused'
            WHERE status = 'pending';
            SQL);
        $refunds->create($this->payment('paid', 900), 5000);
        $this->db->executeStatement(<<<'SQL'
            UPDATE refunds
            SET created_at = now() - CASE status
                WHEN 'sent' THEN interval '900 seconds'
                WHEN 'refused' THEN interval '400 seconds'
                ELSE interval '200 seconds'
            END;
            SQL);
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO outbox_emails (recipient, subject, body, status, created_at, next_attempt_at)
            SELECT
                'a@example.com',
                'Subject',
                'Body',
                e.status,
                now() - e.age * interval '1 second',
                now()
            FROM (VALUES ('pending', 100), ('pending', 20), ('pending', 10), ('sent', 900), ('refused', 500), ('refused', 50)) AS e (status, age);
            SQL);
    }

    private function payment(string $status, int $age): int
    {
        $key = bin2hex(random_bytes(8));
        $orderId = $this->fixtures->order($this->fixtures->account($key.'@example.com'));

        return $this->db->fetchOne(
            <<<'SQL'
                INSERT INTO payments (order_id, request_key, amount_cents, status, created_at, next_check_at)
                VALUES (:order_id, :key, 5000, :status, now() - :age * interval '1 second', now())
                RETURNING id;
                SQL,
            ['order_id' => $orderId, 'key' => $key, 'status' => $status, 'age' => $age],
        );
    }

    /**
     * @return array<string, int|null> The details of the only line about waiting work.
     */
    private function waitingWork(TestHandler $log): array
    {
        $records = array_filter($log->getRecords(), fn ($record) => 'Waiting work' === $record->message);
        self::assertCount(1, $records);

        return array_first($records)->context;
    }

    /**
     * A second connection for a worker, so that killing it leaves the test's alone.
     */
    private function ownConnection(): Connection
    {
        return DriverManager::getConnection($this->db->getParams());
    }

    /**
     * A worker on that connection, which calls $onFirstRead when its expiry job first
     * reads the clock.
     */
    private function worker(Connection $db, TestHandler $log, ?\Closure $onFirstRead = null): WorkerCommand
    {
        $clock = new class($onFirstRead) implements ClockInterface {
            public function __construct(private ?\Closure $onFirstRead)
            {
            }

            public function now(): \DateTimeImmutable
            {
                [$hook, $this->onFirstRead] = [$this->onFirstRead, null];
                if (null !== $hook) {
                    $hook();
                }

                return new \DateTimeImmutable();
            }
        };
        $logger = new Logger('test', [$log]);
        $spots = new SpotCounter($db);

        $requestIds = new RequestIdSubscriber();

        return new WorkerCommand(
            new HoldExpirer($db, $spots, $clock, $logger),
            new CounterCheck($db, $spots),
            new PaymentStore($db, $clock, $requestIds),
            new RefundService($db, $clock, new FakePaymentProvider(), $requestIds, $logger),
            new Outbox($db, $clock, $requestIds),
            new JobLoop($db, $logger),
            $logger,
        );
    }

    private function holdStatus(int $holdId): string
    {
        return $this->db->fetchOne(<<<'SQL'
            SELECT
                status
            FROM holds
            WHERE id = :id;
            SQL, ['id' => $holdId]);
    }

    private function spotsTaken(int $distanceId): int
    {
        return $this->db->fetchOne(<<<'SQL'
            SELECT
                spots_taken
            FROM distances
            WHERE id = :id;
            SQL, ['id' => $distanceId]);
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
