<?php

namespace App\Accounts;

use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/** @implements UserProviderInterface<AccountUser> */
final class AccountUserProvider implements UserProviderInterface
{
    public function __construct(private readonly AccountRepository $accounts)
    {
    }

    /**
     * Purpose: Find the account signing in. The identifier is the email from the request.
     */
    public function loadUserByIdentifier(#[\SensitiveParameter] string $identifier): UserInterface
    {
        // PostgreSQL rejects NUL bytes in text, which would be a 500.
        $user = str_contains($identifier, "\0") ? null : $this->accounts->findByEmail($identifier);

        // No message: exception messages are logged.
        return $user ?? throw new UserNotFoundException();
    }

    /**
     * Purpose: Reload the signed-in user from the database. Under PHP-FPM no objects survive
     * between requests, so Symfony calls this on each signed-in one.
     */
    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof AccountUser) {
            throw new UnsupportedUserException();
        }

        return $this->accounts->findById($user->id) ?? throw new UserNotFoundException();
    }

    public function supportsClass(string $class): bool
    {
        return AccountUser::class === $class;
    }
}
