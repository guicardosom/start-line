<?php

namespace App\Tests\Accounts;

use App\Accounts\AccountUser;
use App\Tests\Support\DatabaseTestCase;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Purpose: Tests account creation, sign-in and sign-out through the API, and that no
 * email or password reaches the logs.
 */
final class AccountApiTest extends DatabaseTestCase
{
    private const EMAIL = 'ana@example.com';
    private const PASSWORD = 'correct-horse-1';

    public function testCreatesAccount(): void
    {
        $this->createAccount();

        self::assertResponseStatusCodeSame(201);
        $id = (int) $this->db->fetchOne(<<<'SQL'
            SELECT
                id
            FROM accounts;
            SQL);
        self::assertSame(['id' => $id, 'email' => self::EMAIL, 'role' => 'runner'], $this->body());
    }

    public function testRejectsEmailInDifferentCase(): void
    {
        $this->createAccount();
        $this->createAccount(['email' => 'ANA@Example.com']);

        $this->assertError(409, 'email_taken');
        self::assertSame(1, (int) $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM accounts;
            SQL));
    }

    #[DataProvider('invalidAccounts')]
    public function testRejectsInvalidInput(string $body, string $contentType = 'application/json'): void
    {
        $this->send('POST', '/accounts', $body, $contentType);

        $this->assertError(422, 'invalid_request');
        self::assertSame(0, (int) $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM accounts;
            SQL));
    }

    /**
     * Purpose: Bodies that must not create an account.
     *
     * @return iterable<string, array{0: string, 1?: string}> Body and, if not JSON, content type.
     */
    public static function invalidAccounts(): iterable
    {
        $valid = ['email' => self::EMAIL, 'password' => self::PASSWORD, 'role' => 'runner'];
        $with = static fn (array $changes): array => [json_encode(array_merge($valid, $changes))];

        yield 'bad email' => $with(['email' => 'not-an-email']);
        yield 'email too long' => $with(['email' => str_repeat('a', 300).'@example.com']);
        yield 'password under 12 characters' => $with(['password' => 'eleven-char']);
        yield 'password too long' => $with(['password' => str_repeat('a', 5000)]);
        yield 'unknown role' => $with(['role' => 'admin']);
        yield 'wrong type' => $with(['password' => 123456789012]);
        yield 'missing field' => [json_encode(['email' => self::EMAIL, 'role' => 'runner'])];
        yield 'not an object' => ['"text"'];
        yield 'malformed JSON' => ['{"email":'];
        yield 'not a JSON content type' => [json_encode($valid), 'text/plain'];
    }

    public function testSignsInAndOut(): void
    {
        $this->createAccount();

        $this->signIn();
        self::assertResponseStatusCodeSame(204);
        $cookie = $this->client->getResponse()->headers->getCookies()[0];
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());

        $this->client->request('DELETE', '/sessions');
        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->userOfNextRequest());
    }

    public function testStaysSignedInOnLaterRequests(): void
    {
        $this->createAccount(['role' => 'organizer']);
        $this->signIn();

        $user = $this->userOfNextRequest();

        self::assertInstanceOf(AccountUser::class, $user);
        self::assertSame((int) $this->db->fetchOne(<<<'SQL'
            SELECT
                id
            FROM accounts;
            SQL), $user->id);
        self::assertSame(['ROLE_ORGANIZER'], $user->getRoles());
    }

    // Session fixation: an attacker gives the victim a session id they know, and
    // waits for them to sign in. That id must not become a signed-in one.
    public function testSignInGivesTheSessionANewId(): void
    {
        $this->createAccount();
        $name = static::getContainer()->get('session.factory')->createSession()->getName();
        $this->client->getCookieJar()->set(new BrowserCookie($name, 'planted-by-an-attacker'));

        $this->signIn();

        self::assertResponseStatusCodeSame(204);
        self::assertNotSame('planted-by-an-attacker', $this->client->getCookieJar()->get($name)->getValue());
    }

    public function testChangingThePasswordSignsOut(): void
    {
        $this->createAccount();
        $this->signIn();
        self::assertNotNull($this->userOfNextRequest());

        // There is no endpoint for this yet, so the row is changed directly.
        $this->db->executeStatement(<<<'SQL'
            UPDATE accounts
            SET password_hash = :password_hash;
            SQL, ['password_hash' => 'a-different-hash']);

        self::assertNull($this->userOfNextRequest());
    }

    public function testSignsInIgnoringEmailCase(): void
    {
        $this->createAccount();

        $this->signIn(['email' => 'Ana@EXAMPLE.com']);

        self::assertResponseStatusCodeSame(204);
    }

    public function testWrongPasswordAndUnknownEmailLookTheSame(): void
    {
        $this->createAccount();

        $this->signIn(['password' => 'wrong-password-1']);
        $this->assertError(401, 'invalid_credentials');

        $this->signIn(['email' => 'nobody@example.com']);
        $this->assertError(401, 'invalid_credentials');
    }

    #[DataProvider('unusableSignIns')]
    public function testRejectsUnusableSignIn(string $body, int $status, string $code, string $contentType = 'application/json'): void
    {
        $this->createAccount();

        $this->send('POST', '/sessions', $body, $contentType);

        $this->assertError($status, $code);
    }

    /**
     * Purpose: Sign-in requests that must fail.
     *
     * @return iterable<string, array{0: string, 1: int, 2: string, 3?: string}> Body, status,
     *         error code and, if not JSON, content type.
     */
    public static function unusableSignIns(): iterable
    {
        $valid = json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD]);
        $long = str_repeat('a', 5000);

        yield 'malformed JSON' => ['{"email":', 422, 'invalid_request'];
        yield 'not an object' => ['[]', 422, 'invalid_request'];
        yield 'missing password' => [json_encode(['email' => self::EMAIL]), 422, 'invalid_request'];
        yield 'missing email' => [json_encode(['password' => self::PASSWORD]), 422, 'invalid_request'];
        yield 'wrong type' => [json_encode(['email' => 5, 'password' => self::PASSWORD]), 422, 'invalid_request'];
        yield 'not a JSON content type' => [$valid, 422, 'invalid_request', 'text/plain'];
        yield 'overlong email' => [json_encode(['email' => $long, 'password' => self::PASSWORD]), 401, 'invalid_credentials'];
        yield 'overlong password' => [json_encode(['email' => self::EMAIL, 'password' => $long]), 401, 'invalid_credentials'];
        yield 'NUL byte in email' => [json_encode(['email' => self::EMAIL."\0", 'password' => self::PASSWORD]), 401, 'invalid_credentials'];
    }

    public function testNonJsonSignInIsRejectedWhenAlreadySignedIn(): void
    {
        $this->createAccount();
        $this->signIn();

        $this->send('POST', '/sessions', 'email=x', 'application/x-www-form-urlencoded');

        $this->assertError(422, 'invalid_request');
    }

    public function testProtectedRequestWithoutASessionIsNotSignedIn(): void
    {
        $this->denyNextRequest();

        $this->assertError(401, 'not_signed_in');
    }

    public function testDeniedRequestWhenSignedInIsForbidden(): void
    {
        $this->createAccount();
        $this->signIn();

        $this->denyNextRequest();

        $this->assertError(403, 'forbidden');
    }

    public function testPasswordIsStoredHashed(): void
    {
        $this->createAccount();

        $hash = $this->db->fetchOne(<<<'SQL'
            SELECT
                password_hash
            FROM accounts;
            SQL);

        self::assertNotSame(self::PASSWORD, $hash);
        self::assertTrue(password_verify(self::PASSWORD, $hash));
    }

    public function testSessionDoesNotHoldThePasswordHash(): void
    {
        $user = new AccountUser(1, '$2y$04$some-stored-hash', 'runner');

        self::assertStringNotContainsString('some-stored-hash', serialize($user));
    }

    public function testEmailsAndPasswordsAreNeverLogged(): void
    {
        $lines = [];
        // Each request gets a fresh application, and so a fresh log handler.
        $collect = function () use (&$lines): void {
            /** @var TestHandler $logs */
            $logs = static::getContainer()->get('monolog.handler.test');
            foreach ($logs->getRecords() as $record) {
                // The formatter production uses: it writes context, extra and exceptions.
                $lines[] = (new JsonFormatter())->format($record);
            }
        };

        $this->createAccount();
        $collect();
        $this->createAccount(['email' => 'ANA@example.com']);
        $collect();
        $this->signIn(['password' => 'wrong-password-1']);
        $collect();
        $this->signIn(['email' => 'nobody@example.com']);
        $collect();
        $this->signIn();
        self::assertResponseStatusCodeSame(204);
        $collect();
        // A signed-in request reloads the user, which Symfony logs too.
        self::assertNotNull($this->userOfNextRequest());
        $collect();
        // Enough failures to be blocked, which is logged too.
        for ($i = 0; $i < 6; ++$i) {
            $this->signIn(['email' => 'blocked@example.com']);
            $collect();
        }
        self::assertResponseStatusCodeSame(429);

        $log = implode('', $lines);
        // Proof that the handler sees what security and request logging write.
        self::assertStringContainsString('"channel":"security"', $log);
        self::assertStringContainsString('"channel":"request"', $log);
        self::assertStringContainsString('BadCredentialsException', $log);
        self::assertStringContainsString('TooManyLoginAttempts', $log);
        foreach (['ana@', 'nobody@', 'blocked@', self::PASSWORD, 'wrong-password-1'] as $secret) {
            self::assertStringNotContainsStringIgnoringCase($secret, $log);
        }
    }

    /**
     * @param array<string, string> $overrides
     */
    private function createAccount(array $overrides = []): void
    {
        $this->send('POST', '/accounts', json_encode(array_merge(
            ['email' => self::EMAIL, 'password' => self::PASSWORD, 'role' => 'runner'],
            $overrides,
        )));
    }

    /**
     * @param array<string, string> $overrides
     */
    private function signIn(array $overrides = []): void
    {
        $this->send('POST', '/sessions', json_encode(array_merge(
            ['email' => self::EMAIL, 'password' => self::PASSWORD],
            $overrides,
        )));
    }

    private function send(string $method, string $path, string $body, string $contentType = 'application/json'): void
    {
        $this->client->request($method, $path, server: ['CONTENT_TYPE' => $contentType], content: $body);
    }

    /** Who Symfony says is signed in during one more request. */
    private function userOfNextRequest(): ?object
    {
        $user = null;
        $this->duringNextRequest(function () use (&$user): void {
            $user = static::getContainer()->get('security.token_storage')->getToken()?->getUser();
        });
        // A failure inside the request would otherwise look like "signed out".
        self::assertResponseIsSuccessful();

        return $user;
    }

    private function denyNextRequest(): void
    {
        $this->duringNextRequest(static fn () => throw new AccessDeniedException());
    }

    // A listener stands in for a protected endpoint, so these tests don't depend on Registration.
    private function duringNextRequest(\Closure $action): void
    {
        // Keeps the application, and so the listener, for the next request.
        $this->client->disableReboot();
        static::getContainer()->get('event_dispatcher')->addListener(
            KernelEvents::REQUEST,
            static function (RequestEvent $event) use ($action): void {
                if ($event->isMainRequest()) {
                    $action();
                }
            },
        );

        $this->client->request('GET', '/health');
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function assertError(int $status, string $code): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertSame('{"error":"'.$code.'"}', $this->client->getResponse()->getContent());
    }
}
