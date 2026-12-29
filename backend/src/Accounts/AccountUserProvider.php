<?php

namespace App\Accounts;

use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Purpose: Loads accounts for Symfony security, at sign-in and on later requests.
 *
 * @implements UserProviderInterface<AccountUser>
 */
final class AccountUserProvider implements UserProviderInterface
{
    /**
     * Purpose: Receive the account storage.
     */
    public function __construct(private readonly AccountRepository $accounts)
    {
    }

    /**
     * Purpose: Find the account signing in.
     *
     * @param string $identifier The email from the request.
     *
     * @return UserInterface The account.
     *
     * @throws UserNotFoundException If there is no account with that email.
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
     *
     * @param UserInterface $user The copy kept in the session.
     *
     * @return UserInterface The account as it is now.
     *
     * @throws UnsupportedUserException If the user isn't an AccountUser.
     * @throws UserNotFoundException    If the account no longer exists.
     */
    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof AccountUser) {
            throw new UnsupportedUserException();
        }

        return $this->accounts->findById($user->id) ?? throw new UserNotFoundException();
    }

    /**
     * Purpose: Tell Symfony which user class this provider loads.
     *
     * @param string $class A user class name.
     *
     * @return bool True for AccountUser.
     */
    public function supportsClass(string $class): bool
    {
        return AccountUser::class === $class;
    }
}
