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

    // The id, not the email: Symfony writes this value to its logs. It is not what
    // people sign in with; AccountUserProvider looks them up by email.
    public function getUserIdentifier(): string
    {
        return (string) $this->id;
    }

    public function getRoles(): array
    {
        // ROLE_RUNNER or ROLE_ORGANIZER. Symfony expects the ROLE_ prefix.
        return ['ROLE_'.strtoupper($this->role)];
    }

    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    // Controls what goes into the session: a short checksum instead of the password
    // hash. Symfony compares it with the database on every request, so changing a
    // password still signs out other sessions.
    public function __serialize(): array
    {
        $data = (array) $this;
        // How PHP names a private property when an object is cast to an array.
        $data["\0".self::class."\0passwordHash"] = hash('crc32c', $this->passwordHash);

        return $data;
    }

    // Required by the interface until Symfony 8. There is no plain password to erase.
    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }
}
