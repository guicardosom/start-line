<?php

namespace App\Tests\Registration;

use App\Registration\HoldService;
use App\Registration\HoldView;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;
use App\Tests\Support\RunsInParallel;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

/**
 * Real processes with their own database connections, like parallel requests.
 */
final class HoldConcurrencyTest extends DatabaseTestCase
{
    use RunsInParallel;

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
     * The gate makes them queue for the hold in a known order, so both ways it can go are
     * tested.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testReleaseRacingAPaymentStartNeverDoesBoth(bool $paymentFirst): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 5);
        [$accountId, $hold] = $this->runnerWithAHold($distanceId, 'runner@example.com');
        $payment = $this->payProcess($accountId, $hold->orderId, 'key-1');
        $release = new Process(['php', 'bin/console', 'app:hold:release', (string) $accountId, (string) $hold->holdId, '--env=test']);

        $this->db->beginTransaction();
        try {
            // The gate: both can still read the hold, but neither can lock or update it.
            $this->db->fetchOne(<<<'SQL'
                SELECT
                    id
                FROM holds
                WHERE id = :id
                FOR UPDATE;
                SQL, ['id' => $hold->holdId]);

            foreach ($paymentFirst ? [$payment, $release] : [$release, $payment] as $i => $process) {
                $process->start();
                $this->waitForBlocked($i + 1, $process);
            }
        } finally {
            $this->db->rollBack();
        }
        $payment->wait();
        $release->wait();

        self::assertSame(
            $paymentFirst ? ['Started', 'PaymentPending'] : ['HoldNotActive', 'Released'],
            [trim($payment->getOutput()), trim($release->getOutput())],
            $payment->getErrorOutput().$release->getErrorOutput(),
        );
        self::assertSame($paymentFirst ? 'active' : 'released', $this->holdStatus($hold->holdId));
        $this->assertSpots($distanceId, $paymentFirst ? 1 : 0);
        $this->assertStarted($paymentFirst ? 1 : 0);
    }

    /**
     * The payment starts just before the 10 minutes run out and commits just after, while
     * the expiry already waits for the hold.
     */
    public function testExpiryRacingAPaymentStartKeepsTheHold(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 5);
        [$accountId, $hold] = $this->runnerWithAHold($distanceId, 'runner@example.com');
        $expiresAt = new \DateTimeImmutable('+5 seconds');
        $this->db->executeStatement(<<<'SQL'
            UPDATE holds
            SET expires_at = :expires_at
            WHERE id = :id;
            SQL, ['expires_at' => $expiresAt->format('Y-m-d\TH:i:s.uP'), 'id' => $hold->holdId]);
        $payment = $this->payProcess($accountId, $hold->orderId, 'key-1');
        $expiry = new Process(['php', 'bin/console', 'app:hold:expire-overdue', '--env=test']);

        $this->db->beginTransaction();
        try {
            // Stops the payment after it has locked the hold and checked the time.
            $this->db->executeStatement('LOCK TABLE registrations IN EXCLUSIVE MODE');
            $payment->start();
            $this->waitForBlocked(1, $payment);
            self::assertLessThan($expiresAt, new \DateTimeImmutable(), 'The payment reached the gate too late.');

            time_sleep_until((float) $expiresAt->format('U.u') + 0.1);
            $expiry->start();
            $this->waitForBlocked(2, $expiry);
        } finally {
            $this->db->rollBack();
        }
        $payment->wait();
        $expiry->wait();

        self::assertSame(['Started', '0'], [trim($payment->getOutput()), trim($expiry->getOutput())], $payment->getErrorOutput().$expiry->getErrorOutput());
        self::assertSame('active', $this->holdStatus($hold->holdId));
        $this->assertSpots($distanceId, 1);
        $this->assertStarted(1);
    }

    public function testParallelPaymentsForOneOrderStartOne(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 5);
        [$accountId, $hold] = $this->runnerWithAHold($distanceId, 'runner@example.com');
        $processes = [];
        for ($i = 0; $i < 5; ++$i) {
            $processes[] = $this->payProcess($accountId, $hold->orderId, "key-{$i}");
        }

        $outcomes = $this->runTogether($processes, 'holds');

        $this->assertOutcomes(['Existing' => 4, 'Started' => 1], $outcomes, $processes);
        $this->assertStarted(1);
    }

    public function testSameParticipantFromTwoAccountsStartsOnePayment(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 5);
        $processes = [];
        foreach (['a', 'b'] as $name) {
            [$accountId, $hold] = $this->runnerWithAHold($distanceId, "{$name}@example.com");
            $processes[] = $this->payProcess($accountId, $hold->orderId, "key-{$name}");
        }

        // The gate is the insert that reserves the participant, the last moment they can meet.
        $outcomes = $this->runTogether($processes, 'registrations');

        $this->assertOutcomes(['RegistrationInProgress' => 1, 'Started' => 1], $outcomes, $processes);
        $this->assertStarted(1);
        $this->assertSpots($distanceId, 2);
    }

    public function testOneNewKeyOnTwoOrdersStartsOnePayment(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 5);
        $processes = [];
        foreach (['Ana Lima' => 'a', 'Bo Diaz' => 'b'] as $participant => $name) {
            [$accountId, $hold] = $this->runnerWithAHold($distanceId, "{$name}@example.com");
            $processes[] = $this->payProcess($accountId, $hold->orderId, 'same-key', $participant);
        }

        // Both have already looked for the key and not found it.
        $outcomes = $this->runTogether($processes, 'payments');

        $this->assertOutcomes(['KeyReused' => 1, 'Started' => 1], $outcomes, $processes);
        $this->assertStarted(1);
        $this->assertSpots($distanceId, 2);
    }

    /**
     * @return array{int, HoldView} The account and its hold.
     */
    private function runnerWithAHold(int $distanceId, string $email): array
    {
        $accountId = $this->fixtures->account($email);

        return [$accountId, static::getContainer()->get(HoldService::class)->startHold($accountId, $distanceId)->hold];
    }

    private function payProcess(int $accountId, int $orderId, string $requestKey, string $name = 'Ana Lima'): Process
    {
        $process = new Process(['php', 'bin/console', 'app:order:pay', (string) $accountId, (string) $orderId, '--env=test']);
        $process->setInput(json_encode([
            'requestKey' => $requestKey,
            'participant' => [
                'name' => $name,
                'birthDate' => '1990-05-17',
                'emergencyContact' => ['name' => 'Rui Lima', 'phone' => '555-0100'],
            ],
            'waiverAccepted' => true,
        ]));

        return $process;
    }

    /**
     * @param array<string, int> $expected  In alphabetical order.
     * @param array<string, int> $outcomes
     * @param list<Process>      $processes
     */
    private function assertOutcomes(array $expected, array $outcomes, array $processes): void
    {
        ksort($outcomes);
        self::assertSame($expected, $outcomes, implode('', array_map(fn (Process $p) => $p->getErrorOutput(), $processes)));
    }

    /**
     * This many payments, each with its participant and its pending registration, and
     * nothing left over from a refused one.
     */
    private function assertStarted(int $expected): void
    {
        self::assertSame(
            ['participants' => $expected, 'registrations' => $expected, 'payments' => $expected],
            $this->db->fetchAssociative(<<<'SQL'
                SELECT
                    (SELECT count(*) FROM participants) AS participants,
                    (SELECT count(*) FROM registrations WHERE status = 'pending') AS registrations,
                    (SELECT count(*) FROM payments WHERE status = 'pending') AS payments;
                SQL),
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
