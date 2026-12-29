<?php

namespace App\Tests\Accounts;

use App\Accounts\AccountUser;
use App\Tests\Support\DatabaseTestCase;

/**
 * Purpose: Tests the sign-in limits (NFR-16).
 *
 * The counters are rows in the database, so they are emptied before each test like any
 * other table. The window is 1 minute; these tests take seconds.
 */
final class SignInThrottlingTest extends DatabaseTestCase
{
    private const PASSWORD = 'correct-horse-1';
    private const PER_EMAIL_LIMIT = 5;
    private const PER_IP_LIMIT = 25;

    public function testBlocksAfterFiveWrongPasswords(): void
    {
        $this->createAccounts('ana@example.com');

        for ($i = 0; $i < self::PER_EMAIL_LIMIT; ++$i) {
            $this->signIn('ana@example.com', 'wrong-password-1');
            $this->assertAnswer(401, 'invalid_credentials');
        }

        $this->signIn('ana@example.com', 'wrong-password-1');
        $this->assertAnswer(429, 'too_many_attempts');
        // Even the right password, and another spelling of the same email.
        $this->signIn('ANA@example.com', self::PASSWORD);
        $this->assertAnswer(429, 'too_many_attempts');
    }

    public function testBlocksAnUnknownEmailTheSameWay(): void
    {
        for ($i = 0; $i < self::PER_EMAIL_LIMIT; ++$i) {
            $this->signIn('nobody@example.com', 'wrong-password-1');
            $this->assertAnswer(401, 'invalid_credentials');
        }

        $this->signIn('nobody@example.com', 'wrong-password-1');
        $this->assertAnswer(429, 'too_many_attempts');
    }

    public function testSuccessClearsTheCountForThatEmail(): void
    {
        $this->createAccounts('ana@example.com');

        for ($round = 0; $round < 3; ++$round) {
            for ($i = 0; $i < self::PER_EMAIL_LIMIT - 1; ++$i) {
                $this->signIn('ana@example.com', 'wrong-password-1');
                $this->assertAnswer(401, 'invalid_credentials');
            }
            $this->signIn('ana@example.com', self::PASSWORD);
            self::assertResponseStatusCodeSame(204);
        }
    }

    // The load test signs in thousands of runners from one address.
    public function testManySuccessfulSignInsFromOneAddressAreNotBlocked(): void
    {
        $emails = array_map(static fn (int $i): string => "runner$i@example.com", range(1, 100));
        $this->createAccounts(...$emails);

        foreach ($emails as $email) {
            $this->signIn($email, self::PASSWORD);
            self::assertResponseStatusCodeSame(204, $email);
        }
    }

    // The price of the per-address limit: others behind the same address wait too.
    public function testFailuresAcrossEmailsBlockTheWholeAddress(): void
    {
        $this->createAccounts('ana@example.com');

        for ($i = 0; $i < self::PER_IP_LIMIT; ++$i) {
            $this->signIn("guess$i@example.com", 'wrong-password-1');
            $this->assertAnswer(401, 'invalid_credentials');
        }

        $this->signIn('ana@example.com', self::PASSWORD);
        $this->assertAnswer(429, 'too_many_attempts');

        $this->signIn('ana@example.com', self::PASSWORD, '203.0.113.7');
        self::assertResponseStatusCodeSame(204);
    }

    public function testCountersAreStoredWithoutTheEmail(): void
    {
        $this->signIn('nobody@example.com', 'wrong-password-1');

        $rows = $this->db->fetchAllNumeric(<<<'SQL'
            SELECT
                item_id,
                encode(item_data, 'escape')
            FROM cache_items;
            SQL);

        // One counter for the address, one for the email and address together.
        self::assertCount(2, $rows);
        $stored = json_encode($rows);
        self::assertStringNotContainsStringIgnoringCase('nobody', $stored);
        self::assertStringNotContainsString('127.0.0.1', $stored);
    }

    private function createAccounts(string ...$emails): void
    {
        // Hashed once and inserted directly: much faster than the API.
        $hash = static::getContainer()->get('security.password_hasher_factory')
            ->getPasswordHasher(AccountUser::class)
            ->hash(self::PASSWORD);

        foreach ($emails as $email) {
            $this->db->insert('accounts', ['email' => $email, 'password_hash' => $hash, 'role' => 'runner']);
        }
    }

    private function signIn(string $email, string $password, string $address = '127.0.0.1'): void
    {
        $this->client->request(
            'POST',
            '/sessions',
            server: ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $address],
            content: json_encode(['email' => $email, 'password' => $password]),
        );
    }

    private function assertAnswer(int $status, string $code): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertSame('{"error":"'.$code.'"}', $this->client->getResponse()->getContent());
    }
}
