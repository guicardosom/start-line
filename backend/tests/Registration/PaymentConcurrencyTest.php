<?php

namespace App\Tests\Registration;

use App\Registration\HoldService;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;
use App\Tests\Support\RunsInParallel;
use Symfony\Component\Process\Process;

/**
 * Real processes with their own database connections, like parallel requests.
 */
final class PaymentConcurrencyTest extends DatabaseTestCase
{
    use RunsInParallel;

    private string $chargesFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chargesFile = tempnam(sys_get_temp_dir(), 'charges');
    }

    protected function tearDown(): void
    {
        unlink($this->chargesFile);

        parent::tearDown();
    }

    /**
     * A runner who presses Pay five times (AT-2, NFR-2).
     */
    public function testFiveIdenticalPaymentsChargeOnce(): void
    {
        $fixtures = new Fixtures($this->db);
        $accountId = $fixtures->account();
        $distanceId = $fixtures->distance($fixtures->event(), capacity: 5);
        $orderId = static::getContainer()->get(HoldService::class)->startHold($accountId, $distanceId)->hold->orderId;
        $processes = [];
        for ($i = 0; $i < 5; ++$i) {
            $process = new Process(
                ['php', 'bin/console', 'app:order:pay', (string) $accountId, (string) $orderId, '--env=test'],
                // The processes share no memory, so each one's fake provider writes to this file.
                env: ['FAKE_PAYMENTS_FILE' => $this->chargesFile],
            );
            $process->setInput(json_encode(['requestKey' => 'the-same-request-key'] + Fixtures::paymentBody()));
            $processes[] = $process;
        }

        $outcomes = $this->runTogether($processes, 'payments');

        $errors = implode('', array_map(fn (Process $p) => $p->getErrorOutput(), $processes));
        self::assertSame(['the-same-request-key'], file($this->chargesFile, \FILE_IGNORE_NEW_LINES), $errors);
        // Pending is for those who asked while the one that charged was still waiting.
        self::assertSame([], array_diff(array_keys($outcomes), ['Confirmed', 'Pending']), $errors);
        self::assertGreaterThanOrEqual(1, $outcomes['Confirmed'] ?? 0, $errors);
        self::assertSame(5, array_sum($outcomes));
        self::assertSame(['paid'], $this->statuses('payments'));
        self::assertSame(['confirmed'], $this->statuses('registrations'));
    }

    /**
     * @return list<string>
     */
    private function statuses(string $table): array
    {
        return $this->db->fetchFirstColumn('SELECT status FROM '.$this->db->quoteSingleIdentifier($table));
    }
}
