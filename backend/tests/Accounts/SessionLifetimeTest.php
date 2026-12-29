<?php

namespace App\Tests\Accounts;

use App\Tests\Support\DatabaseTestCase;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Purpose: Tests that a session expires 2 hours after its last use.
 *
 * Other tests use a mock session, so this one calls the real session handler the way PHP
 * does at the start and end of a request.
 */
final class SessionLifetimeTest extends DatabaseTestCase
{
    private const TWO_HOURS = 7200;

    public function testSessionLastsTwoHoursFromItsLastUse(): void
    {
        $handler = $this->handler();

        // Sign-in: PHP writes a new session.
        $handler->open('', 'PHPSESSID');
        $handler->write('some-id', 'data');
        $handler->close();
        $this->assertExpiresInTwoHours();

        // A later request that only reads: PHP then calls updateTimestamp()
        // instead of write() (the "lazy_write" setting).
        $this->setExpiry(time() + 60);
        $handler->open('', 'PHPSESSID');
        self::assertSame('data', $handler->read('some-id'));
        $handler->updateTimestamp('some-id', 'data');
        $handler->close();
        $this->assertExpiresInTwoHours();
    }

    public function testExpiredSessionIsNotRead(): void
    {
        $handler = $this->handler();
        $handler->open('', 'PHPSESSID');
        $handler->write('some-id', 'data');
        $handler->close();

        $this->setExpiry(time() - 1);
        $handler->open('', 'PHPSESSID');

        self::assertSame('', $handler->read('some-id'));
    }

    private function handler(): PdoSessionHandler
    {
        return static::getContainer()->get(PdoSessionHandler::class);
    }

    private function setExpiry(int $time): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE sessions
            SET sess_lifetime = :sess_lifetime;
            SQL, ['sess_lifetime' => $time]);
    }

    private function assertExpiresInTwoHours(): void
    {
        $expiry = (int) $this->db->fetchOne(<<<'SQL'
            SELECT
                sess_lifetime
            FROM sessions;
            SQL);

        // A few seconds of slack for the clock moving during the test.
        self::assertEqualsWithDelta(time() + self::TWO_HOURS, $expiry, 5);
    }
}
