<?php

namespace App\Accounts;

use Doctrine\DBAL\Connection;

final class AccountRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @return int|null the new id, or null if the email is taken (ignoring case)
     */
    public function create(string $email, string $passwordHash, string $role): ?int
    {
        // ON CONFLICT instead of catching the unique violation: PostgreSQL writes
        // every error to its own log, and that error quotes the email.
        $id = $this->db->fetchOne(
            'INSERT INTO accounts (email, password_hash, role) VALUES (:email, :password_hash, :role)
             ON CONFLICT (lower(email)) DO NOTHING RETURNING id',
            ['email' => $email, 'password_hash' => $passwordHash, 'role' => $role],
        );

        // fetchOne() returns false, not null, when there is no row.
        return false === $id ? null : (int) $id;
    }

    public function findByEmail(string $email): ?AccountUser
    {
        return $this->toUser($this->db->fetchAssociative(
            'SELECT id, password_hash, role FROM accounts WHERE lower(email) = lower(:email)',
            ['email' => $email],
        ));
    }

    public function findById(int $id): ?AccountUser
    {
        return $this->toUser($this->db->fetchAssociative(
            'SELECT id, password_hash, role FROM accounts WHERE id = :id',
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
