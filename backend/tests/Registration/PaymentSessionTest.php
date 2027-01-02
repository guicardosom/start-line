<?php

namespace App\Tests\Registration;

use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;
use App\Tests\Support\WebServer;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * What happens to the session while a payment waits for the provider (D-37).
 *
 * The other API tests use a fake session and one database connection, so they can't show
 * this. These call a real web server, and the payment stand-in takes 2 seconds to answer.
 */
final class PaymentSessionTest extends DatabaseTestCase
{
    private const ACCOUNT = ['email' => 'runner@example.com', 'password' => 'a-long-test-password'];

    /** The stand-in answers this token after 2 seconds. */
    private const TOKEN = 'tok_slow';

    private ?WebServer $server = null;

    /** Keeps cookies between requests, as a runner's browser does. */
    private HttpBrowser $browser;

    /** Sends the payment without waiting for the answer. */
    private HttpClientInterface $http;

    private int $orderId;

    /** @var list<string> The keys sent so far, to redact them from failure messages. */
    private array $requestKeys = [];

    protected function setUp(): void
    {
        parent::setUp();

        $fixtures = new Fixtures($this->db);
        $distanceId = $fixtures->distance($fixtures->event());

        // The name of the test database replaces the development one in the URL.
        $database = $this->db->fetchOne('SELECT current_database()');
        $this->server = WebServer::start(preg_replace('#/[^/?]+(?=\?|$)#', '/'.$database, $_SERVER['DATABASE_URL'], 1));
        $this->browser = new HttpBrowser();
        $this->http = HttpClient::create();

        $this->send('POST', '/accounts', self::ACCOUNT + ['role' => 'runner'], 201);
        $this->send('POST', '/sessions', self::ACCOUNT, 204);
        $this->orderId = $this->send('POST', '/holds', ['distanceId' => $distanceId], 201)['orderId'];
    }

    protected function tearDown(): void
    {
        $this->server?->stop();

        parent::tearDown();
    }

    public function testAWaitingPaymentHoldsOneConnection(): void
    {
        $payment = $this->startPayment();

        // A closed connection takes a moment to leave pg_stat_activity, so ask for up to a
        // second, which is less than the provider takes.
        $deadline = microtime(true) + 1;
        do {
            usleep(20_000);
            $connections = $this->db->fetchOne(
                <<<'SQL'
                    SELECT
                        count(*)
                    FROM pg_stat_activity
                    WHERE datname = current_database()
                        AND application_name = :application_name;
                    SQL,
                ['application_name' => WebServer::APPLICATION_NAME],
            );
        } while (1 !== $connections && microtime(true) < $deadline);

        self::assertTrue($this->isPaymentPending(), 'The payment ended before the connections were counted.'.$this->diagnostics($payment));
        self::assertSame(1, $connections, $this->diagnostics($payment));

        $this->finishPayment($payment);
    }

    public function testARunnerIsStillSignedInAfterPaying(): void
    {
        $sessionId = $this->sessionId();

        $payment = $this->startPayment();
        $answer = $this->finishPayment($payment);

        // The browser keeps the cookie it has. One sent here could replace a newer one.
        self::assertSame([], preg_grep('/\APHPSESSID=/', $payment->getHeaders()['set-cookie'] ?? []));
        self::assertSame($sessionId, $this->sessionId());

        $registrations = $this->send('GET', '/registrations', null, 200);
        self::assertSame([$answer['registrationId']], array_column($registrations, 'id'));
    }

    public function testPayingExtendsTheSession(): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                UPDATE sessions
                SET sess_lifetime = :expiry;
                SQL,
            ['expiry' => time() + 60],
        );

        $this->finishPayment($this->startPayment());

        $expiry = $this->db->fetchOne(<<<'SQL'
            SELECT
                sess_lifetime
            FROM sessions;
            SQL);
        self::assertEqualsWithDelta(7200, $expiry - time(), 5);
    }

    public function testSigningOutWhilePayingStaysSignedOut(): void
    {
        $payment = $this->startPayment();

        // Another tab of the same browser.
        $this->send('DELETE', '/sessions', null, 204);
        self::assertTrue($this->isPaymentPending(), 'The payment ended before the sign-out.'.$this->diagnostics($payment));
        $this->finishPayment($payment);

        $this->send('GET', '/registrations', null, 401);
        self::assertSame(0, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM sessions;
            SQL));
    }

    /**
     * The payment's answer comes after the new sign-in, so it must not bring the old cookie.
     */
    public function testSigningInAgainWhilePayingKeepsTheNewSession(): void
    {
        $oldSessionId = $this->sessionId();
        $payment = $this->startPayment();

        // Another tab of the same browser.
        $this->send('DELETE', '/sessions', null, 204);
        $this->send('POST', '/sessions', self::ACCOUNT, 204);
        $newSessionId = $this->sessionId();
        self::assertNotSame($oldSessionId, $newSessionId);
        self::assertTrue($this->isPaymentPending(), 'The payment ended before the second sign-in.'.$this->diagnostics($payment));
        $this->finishPayment($payment);

        self::assertSame($newSessionId, $this->sessionId());
        $this->send('GET', '/registrations', null, 200);
    }

    /**
     * Sends a payment that the provider takes 2 seconds to answer, and returns once it is
     * waiting: the app saves the "pending" payment just before it calls the provider.
     */
    private function startPayment(): ResponseInterface
    {
        $this->requestKeys[] = $requestKey = bin2hex(random_bytes(16));
        $response = $this->http->request('POST', $this->server->url.'/orders/'.$this->orderId.'/payments', [
            'headers' => [
                // New every time: the stand-in answers a key it knows at once.
                'Idempotency-Key' => $requestKey,
                'Cookie' => 'PHPSESSID='.$this->sessionId(),
            ],
            'json' => array_merge(Fixtures::paymentBody(), ['paymentToken' => self::TOKEN]),
        ]);

        $deadline = microtime(true) + 10;
        do {
            $answered = $this->hasAnswered($response);
            $pending = $this->isPaymentPending();
        } while (!$pending && !$answered && microtime(true) < $deadline);
        self::assertTrue($pending, 'No payment started waiting.'.$this->diagnostics($response));

        return $response;
    }

    /**
     * Waits for the answer, which must be "confirmed", and gives its cookies to the browser.
     *
     * @return array<string, mixed>
     */
    private function finishPayment(ResponseInterface $payment): array
    {
        // Waits for the answer.
        $status = $payment->getStatusCode();
        $payment->getContent(false);
        self::assertSame(200, $status, $this->diagnostics($payment));
        $this->browser->getCookieJar()->updateFromSetCookie($payment->getHeaders()['set-cookie'] ?? [], $this->server->url);
        $answer = $payment->toArray();
        self::assertSame('confirmed', $answer['status'], $this->diagnostics($payment));

        return $answer;
    }

    /**
     * Also moves the request along: HttpClient only makes progress while it is asked for the
     * response, for at most 20 ms here.
     */
    private function hasAnswered(ResponseInterface $response): bool
    {
        foreach ($this->http->stream($response, 0.02) as $chunk) {
            if ($chunk->isTimeout()) {
                return false;
            }
            if ($chunk->isFirst()) {
                // Once it is read, an error status no longer throws from this loop.
                $response->getStatusCode();
            }
        }

        return true;
    }

    /**
     * For a failure message: what the server wrote, and the payment's answer if it has one.
     */
    private function diagnostics(?ResponseInterface $payment = null): string
    {
        $text = "\nWeb server error output:\n".$this->server->errorOutput();
        if (null !== $payment && $this->hasAnswered($payment)) {
            $text .= "\nPayment answer: ".$payment->getStatusCode().' '.$payment->getContent(false);
        }

        return $this->redact($text);
    }

    /**
     * Security: Test output is kept in CI logs, so no email, name, password, token or request
     * key goes into it, even though these are made up. Pass every server text through here.
     */
    private function redact(string $text): string
    {
        $body = Fixtures::paymentBody();
        $secrets = [
            self::ACCOUNT['email'],
            self::ACCOUNT['password'],
            $body['participant']['name'],
            $body['participant']['emergencyContact']['name'],
            $body['participant']['emergencyContact']['phone'],
            self::TOKEN,
            ...$this->requestKeys,
        ];

        // Ignoring case, which also covers the normalized names.
        return str_ireplace($secrets, '[redacted]', $text);
    }

    private function isPaymentPending(): bool
    {
        return $this->db->fetchOne(<<<'SQL'
            SELECT
                EXISTS (
                    SELECT
                        1
                    FROM payments
                    WHERE status = 'pending'
                );
            SQL);
    }

    private function sessionId(): string
    {
        return $this->browser->getCookieJar()->get('PHPSESSID', '/', '127.0.0.1')->getValue();
    }

    /**
     * Sends a request from the browser and waits for the answer.
     *
     * @param array<string, mixed>|null $body Sent as JSON.
     *
     * @return mixed The decoded answer, or null if it is empty.
     */
    private function send(string $method, string $path, ?array $body, int $expectedStatus): mixed
    {
        $url = $this->server->url.$path;
        null === $body ? $this->browser->request($method, $url) : $this->browser->jsonRequest($method, $url, $body);

        $response = $this->browser->getInternalResponse();
        self::assertSame(
            $expectedStatus,
            $response->getStatusCode(),
            $this->redact('Answer: '.$response->getStatusCode().' '.$response->getContent()).$this->diagnostics(),
        );

        return '' === $response->getContent() ? null : json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
