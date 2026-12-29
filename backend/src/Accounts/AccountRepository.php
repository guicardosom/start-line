<?php

namespace App\Accounts;

use Doctrine\DBAL\Connection;

/**
 * Purpose: The only application code that reads and writes the accounts table, apart from
 * the load test reset. Other modules use it instead of querying the table (NFR-14).
 */
final class AccountRepository
{
    /**
     * Purpose: Receive the database connection.
     */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Purpose: Add an account.
     * Changes: Adds one row, or nothing if the email is taken.
     * Concurrency: One statement, so of two requests for one email only one succeeds.
     *
     * @param string $email        Stored as given; unique ignoring case.
     * @param string $passwordHash An already hashed password, never the plain one.
     * @param string $role         "runner" or "organizer".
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

    /**
     * Purpose: Find the account to sign in.
     *
     * @param string $email Matched ignoring case.
     *
     * @return AccountUser|null The account, or null if there is none.
     */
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

    /**
     * Purpose: Reload a signed-in account.
     *
     * @param int $id The account ID.
     *
     * @return AccountUser|null The account, or null if there is none.
     */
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
     * @param array<string, mixed>|false $row
     */
    private function toUser(array|false $row): ?AccountUser
    {
        return false === $row ? null : new AccountUser((int) $row['id'], $row['password_hash'], $row['role']);
    }
}
