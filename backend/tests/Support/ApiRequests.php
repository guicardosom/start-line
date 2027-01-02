<?php

namespace App\Tests\Support;

use App\Accounts\AccountUser;

/**
 * Helpers for tests that call the API. They need a DatabaseTestCase.
 */
trait ApiRequests
{
    private function signInAs(int $accountId, string $role = 'runner'): void
    {
        // Skips POST /sessions but goes through the same user provider on each request.
        $hash = $this->db->fetchOne(<<<'SQL'
            SELECT
                password_hash
            FROM accounts
            WHERE id = :id;
            SQL, ['id' => $accountId]);
        $this->client->loginUser(new AccountUser($accountId, $hash, $role));
    }

    private function assertError(int $status, string $code): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertSame(['error' => $code], $this->json());
    }

    private function json(): mixed
    {
        return json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
