<?php

namespace App\Tests\Accounts;

use App\Tests\Support\DatabaseTestCase;

/**
 * A crashed request leaves its advisory locks on a persistent connection, so the sign-in
 * lock needs a connection that closes with the request (D-18).
 */
final class SignInLockConnectionTest extends DatabaseTestCase
{
    public function testTheSignInLockIsNotTakenOnTheMainConnection(): void
    {
        $lock = static::getContainer()->get('app.sign_in_lock_factory')->createLock('some-key');
        self::assertTrue($lock->acquire());

        try {
            $onMainConnection = $this->db->fetchOne(
                <<<'SQL'
                    SELECT
                        count(*)
                    FROM pg_locks
                    WHERE locktype = 'advisory'
                        AND pid = pg_backend_pid();
                    SQL,
            );
            self::assertSame(0, $onMainConnection);
        } finally {
            $lock->release();
        }
    }
}
