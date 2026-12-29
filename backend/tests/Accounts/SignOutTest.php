<?php

namespace App\Tests\Accounts;

use App\Accounts\AccountController;
use App\Accounts\AccountRepository;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Purpose: Tests that signing out starts the session before destroying it.
 *
 * The test environment's mock session starts itself when invalidated; PHP's real one
 * doesn't, and then silently keeps the stored session. So this checks the order of the two
 * calls.
 */
final class SignOutTest extends TestCase
{
    public function testStartsTheSessionBeforeDestroyingIt(): void
    {
        $calls = [];
        $session = $this->createStub(SessionInterface::class);
        $session->method('getName')->willReturn('PHPSESSID');
        $session->method('start')->willReturnCallback(function () use (&$calls): bool {
            $calls[] = 'start';

            return true;
        });
        $session->method('invalidate')->willReturnCallback(function () use (&$calls): bool {
            $calls[] = 'invalidate';

            return true;
        });
        $request = new Request(cookies: ['PHPSESSID' => 'abc']);
        $request->setSession($session);
        $controller = new AccountController(
            new AccountRepository($this->createStub(Connection::class)),
            $this->createStub(PasswordHasherFactoryInterface::class),
            $this->createStub(ValidatorInterface::class),
        );

        $controller->signOut($request, $this->createStub(TokenStorageInterface::class));

        self::assertSame(['start', 'invalidate'], $calls);
    }
}
