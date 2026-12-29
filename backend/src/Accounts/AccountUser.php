<?php

namespace App\Accounts;

use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Purpose: The signed-in account. Symfony keeps a copy of it in the session.
 */
final class AccountUser implements UserInterface, PasswordAuthenticatedUserInterface
{
    /**
     * Purpose: Describe one account.
     *
     * @param int    $id           The account ID.
     * @param string $passwordHash The stored password hash.
     * @param string $role         "runner" or "organizer".
     */
    public function __construct(
        public readonly int $id,
        private readonly string $passwordHash,
        private readonly string $role,
    ) {
    }

    /**
     * Purpose: Name the user for Symfony.
     * Security: The ID, not the email, because Symfony writes this value to its logs (NFR-11).
     * It is not what people sign in with: AccountUserProvider looks them up by email.
     *
     * @return string The account ID.
     */
    public function getUserIdentifier(): string
    {
        return (string) $this->id;
    }

    /**
     * Purpose: Give the user's role in Symfony's form, which needs the ROLE_ prefix.
     *
     * @return list<string> ROLE_RUNNER or ROLE_ORGANIZER.
     */
    public function getRoles(): array
    {
        // ROLE_RUNNER or ROLE_ORGANIZER. Symfony expects the ROLE_ prefix.
        return ['ROLE_'.strtoupper($this->role)];
    }

    /**
     * Purpose: Give Symfony the stored hash to check a password against.
     *
     * @return string The password hash.
     */
    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    /**
     * Purpose: Choose what goes into the session: a short checksum instead of the password hash.
     * PHP calls this when it serializes the object.
     * Security: Symfony compares the checksum with the database on every request, so changing a
     * password still signs out other sessions.
     *
     * @return array<string, mixed> The object's properties, with the hash replaced.
     */
    public function __serialize(): array
    {
        $data = (array) $this;
        // How PHP names a private property when an object is cast to an array.
        $data["\0".self::class."\0passwordHash"] = hash('crc32c', $this->passwordHash);

        return $data;
    }

    /**
     * Purpose: Do nothing: there is no plain password to erase. The interface requires it
     * until Symfony 8.
     */
    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }
}
