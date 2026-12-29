<?php

namespace App\Accounts;

use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The signed-in account. Symfony keeps a copy of it in the session.
 */
final class AccountUser implements UserInterface, PasswordAuthenticatedUserInterface
{
    public function __construct(
        public readonly int $id,
        private readonly string $passwordHash,
        private readonly string $role,
    ) {
    }

    /**
     * Returns the account ID, not the email people sign in with.
     *
     * Security: Symfony writes this value to its logs, so it must not be the email (NFR-11).
     */
    public function getUserIdentifier(): string
    {
        return (string) $this->id;
    }

    /** @return list<string> ROLE_RUNNER or ROLE_ORGANIZER. Symfony expects the ROLE_ prefix. */
    public function getRoles(): array
    {
        // ROLE_RUNNER or ROLE_ORGANIZER. Symfony expects the ROLE_ prefix.
        return ['ROLE_'.strtoupper($this->role)];
    }

    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    /**
     * Keeps the password hash out of the session, storing a short checksum instead.
     *
     * Security: Symfony compares the checksum with the database on every request, so changing a
     * password still signs out other sessions.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $data = (array) $this;
        // How PHP names a private property when an object is cast to an array.
        $data["\0".self::class."\0passwordHash"] = hash('crc32c', $this->passwordHash);

        return $data;
    }

    /**
     * Does nothing. The interface requires it until Symfony 8.
     */
    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }
}
