<?php

namespace App\Tests\Accounts;

use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\RunsInParallel;
use Symfony\Component\Process\Process;

/**
 * Real processes with their own database connections, like parallel requests.
 */
final class AccountConcurrencyTest extends DatabaseTestCase
{
    use RunsInParallel;

    public function testParallelSignupsForOneEmailCreateOneAccount(): void
    {
        $processes = [];
        for ($i = 0; $i < 10; $i++) {
            // Differing only in case, which must still count as the same email.
            $email = 0 === $i % 2 ? 'ana@example.com' : 'Ana@Example.com';
            $processes[] = new Process(['php', 'tests/Support/create-account.php', $email]);
        }

        $outcomes = $this->runTogether($processes, 'accounts');

        self::assertSame(['created' => 1, 'taken' => 9], [
            'created' => $outcomes['created'] ?? 0,
            'taken' => $outcomes['taken'] ?? 0,
        ]);
        self::assertSame(1, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM accounts;
            SQL));
    }
}
