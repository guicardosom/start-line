<?php

namespace App\Tests\Registration;

use App\Registration\CheckoutOutcome;
use App\Registration\CheckoutService;
use App\Registration\HoldExpirer;
use App\Registration\HoldService;
use App\Registration\HoldView;
use App\Registration\ParticipantDetails;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;
use App\Tests\Support\RunsInParallel;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

/**
 * Real processes with their own database connections, like a request and the workers.
 */
final class RegistrationConcurrencyTest extends DatabaseTestCase
{
    use RunsInParallel;

    private Fixtures $fixtures;
    private int $distanceId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new Fixtures($this->db);
        $this->distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 1);
    }

    /**
     * The payment is answered just as its hold reaches the end of the 2 extra minutes (D-25).
     * The gate makes them queue for the hold in a known order, so both ways it can go are
     * tested. If the expiry wins, the spot it returned is the one that is left.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testFinishRacingExpiry(bool $finishFirst): void
    {
        $hold = $this->pendingPayment();
        $this->makeOverdue($hold);
        $finish = $this->finishProcess();
        $expiry = new Process(['php', 'bin/console', 'app:hold:expire-overdue', '--env=test']);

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

            foreach ($finishFirst ? [$finish, $expiry] : [$expiry, $finish] as $i => $process) {
                $process->start();
                $this->waitForBlocked($i + 1, $process);
            }
        } finally {
            $this->db->rollBack();
        }
        $finish->wait();
        $expiry->wait();

        self::assertSame(
            ['Confirmed', $finishFirst ? '0' : '1'],
            [trim($finish->getOutput()), trim($expiry->getOutput())],
            $finish->getErrorOutput().$expiry->getErrorOutput(),
        );
        $this->assertFinished([
            'hold' => $finishFirst ? 'used' : 'expired',
            'order' => 'completed',
            'spots' => 1,
            'registrations' => 1,
            'refunds' => 0,
            'emails' => 1,
        ]);
    }

    /**
     * For example the request that made the charge and the worker that asked about it.
     */
    #[TestWith(['in time'])]
    #[TestWith(['late, with spots left'])]
    #[TestWith(['late, sold out'])]
    public function testFinishingOnePaymentFromSeveralProcesses(string $case): void
    {
        if ('late, with spots left' === $case) {
            // More than one spot, so taking a second one would show in the count.
            $this->distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 10);
        }
        $hold = $this->pendingPayment();
        if ('in time' !== $case) {
            $this->makeOverdue($hold);
            self::assertTrue(static::getContainer()->get(HoldExpirer::class)->expire($hold->holdId));
        }
        if ('late, sold out' === $case) {
            static::getContainer()->get(HoldService::class)->startHold($this->fixtures->account('other@example.com'), $this->distanceId);
        }
        $processes = [];
        for ($i = 0; $i < 5; ++$i) {
            $processes[] = $this->finishProcess();
        }

        $outcomes = $this->runTogether($processes, 'holds');

        $refunded = 'late, sold out' === $case;
        $errors = implode('', array_map(fn (Process $p) => $p->getErrorOutput(), $processes));
        self::assertSame([$refunded ? 'Refunded' : 'Confirmed' => 5], $outcomes, $errors);
        $this->assertFinished([
            'hold' => 'in time' === $case ? 'used' : 'expired',
            'order' => $refunded ? 'refunded' : 'completed',
            'spots' => 1,
            'registrations' => $refunded ? 0 : 1,
            'refunds' => $refunded ? 1 : 0,
            'emails' => 1,
        ]);
    }

    private function pendingPayment(): HoldView
    {
        $accountId = $this->fixtures->account();
        $hold = static::getContainer()->get(HoldService::class)->startHold($accountId, $this->distanceId)->hold;
        $participant = ParticipantDetails::fromArray([
            'participant' => [
                'name' => 'Ana Lima',
                'birthDate' => '1990-05-17',
                'emergencyContact' => ['name' => 'Rui Lima', 'phone' => '555-0100'],
            ],
            'waiverAccepted' => true,
        ]);
        $result = static::getContainer()->get(CheckoutService::class)->start($accountId, $hold->orderId, $participant, 'key-1');
        self::assertSame(CheckoutOutcome::Started, $result->outcome);

        return $hold;
    }

    /**
     * Past the 2 extra minutes, so that even a hold with a pending payment expires.
     */
    private function makeOverdue(HoldView $hold): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                UPDATE holds
                SET expires_at = :expires_at
                WHERE id = :id;
                SQL,
            ['expires_at' => (new \DateTimeImmutable('-3 minutes'))->format(\DATE_ATOM), 'id' => $hold->holdId],
        );
    }

    private function finishProcess(): Process
    {
        return new Process(['php', 'tests/Support/finish-payment.php', 'key-1']);
    }

    /**
     * @param array{hold: string, order: string, spots: int, registrations: int, refunds: int, emails: int} $expected
     */
    private function assertFinished(array $expected): void
    {
        self::assertSame($expected, $this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    h.status AS hold,
                    o.status AS order,
                    d.spots_taken AS spots,
                    (SELECT count(*) FROM registrations WHERE status = 'confirmed') AS registrations,
                    (SELECT count(*) FROM refunds) AS refunds,
                    (SELECT count(*) FROM outbox_emails) AS emails
                FROM payments AS p
                INNER JOIN orders AS o
                    ON o.id = p.order_id
                INNER JOIN holds AS h
                    ON h.order_id = o.id
                INNER JOIN distances AS d
                    ON d.id = h.distance_id
                WHERE p.status = 'paid';
                SQL,
        ));
    }
}
