<?php

namespace App\Tests\Accounts;

use App\Tests\Support\DatabaseTestCase;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\DoctrineDbalPostgreSqlStore;

/**
 * Without the lock the limits still pass every one-request-at-a-time test, but parallel
 * attempts overwrite each other's count. So this holds the lock from a second database
 * session and expects the limiter to wait for it.
 */
final class SignInLimiterLockTest extends DatabaseTestCase
{
    #[DataProvider('limiters')]
    public function testCountingWaitsForThePostgreSqlLock(string $name): void
    {
        $other = DriverManager::getConnection($this->db->getParams());
        // The limiter names its lock "<limiter>-<key>".
        $lock = (new LockFactory(new DoctrineDbalPostgreSqlStore($other)))->createLock($name.'-some-key');
        self::assertTrue($lock->acquire());
        // Give up quickly instead of waiting for ever.
        static::getContainer()->get('doctrine.dbal.lock_connection')->executeStatement("SET lock_timeout = '200ms'");

        try {
            $this->expectException(LockAcquiringException::class);
            static::getContainer()->get('limiter.'.$name)->create('some-key')->consume();
        } finally {
            $lock->release();
            $other->close();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function limiters(): iterable
    {
        yield 'per email' => ['sign_in_per_email'];
        yield 'per address' => ['sign_in_per_address'];
    }
}
