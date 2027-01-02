<?php

namespace App\Accounts;

use Doctrine\DBAL\Connection;

/**
 * The accounts table. Other modules use this instead of querying it (NFR-14).
 */
final class AccountRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Adds an account.
     *
     * Concurrency: One INSERT, and the unique index uq_accounts_email allows each email once,
     * ignoring case.
     *
     * @see \App\Tests\Accounts\AccountConcurrencyTest::testParallelSignupsForOneEmailCreateOneAccount()
     *
     * @param string $passwordHash An already hashed password, never the plain one.
     *
     * @return int|null The new ID, or null if the email is taken.
     */
    public function create(string $email, string $passwordHash, string $role): ?int
    {
        // ON CONFLICT instead of catching the unique violation: PostgreSQL writes
        // every error to its own log, and that error quotes the email.
        $id = $this->db->fetchOne(
            <<<'SQL'
                INSERT INTO accounts (email, password_hash, role)
                VALUES (:email, :password_hash, :role)
                ON CONFLICT (lower(email)) DO NOTHING
                RETURNING id;
                SQL,
            ['email' => $email, 'password_hash' => $passwordHash, 'role' => $role],
        );

        // fetchOne() returns false, not null, when there is no row.
        return false === $id ? null : (int) $id;
    }

    public function findByEmail(string $email): ?AccountUser
    {
        return $this->toUser($this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    id,
                    password_hash,
                    role
                FROM accounts
                WHERE lower(email) = lower(:email);
                SQL,
            ['email' => $email],
        ));
    }

    public function findById(int $id): ?AccountUser
    {
        return $this->toUser($this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    id,
                    password_hash,
                    role
                FROM accounts
                WHERE id = :id;
                SQL,
            ['id' => $id],
        ));
    }

    /**
     * Security: For sending email only. AccountUser leaves the address out because it is saved
     * in the session.
     *
     * @return string|null Null if there is no such account.
     */
    public function emailFor(int $id): ?string
    {
        $email = $this->db->fetchOne(
            <<<'SQL'
                SELECT
                    email
                FROM accounts
                WHERE id = :id;
                SQL,
            ['id' => $id],
        );

        return false === $email ? null : $email;
    }

    /**
     * @param array<string, mixed>|false $row
     */
    private function toUser(array|false $row): ?AccountUser
    {
        return false === $row ? null : new AccountUser((int) $row['id'], $row['password_hash'], $row['role']);
    }
}
