<?php

namespace App\Tests\Payments;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The payment stand-in (D-23), over HTTP to its container.
 *
 * It keeps its data between test runs, so every test uses new keys and compares how much
 * /totals changed.
 */
final class PaymentStandInTest extends TestCase
{
    private HttpClientInterface $http;

    protected function setUp(): void
    {
        $this->http = HttpClient::createForBaseUri('http://payments:8080');
    }

    public function testRepeatedKeyChargesOnce(): void
    {
        $key = $this->newKey();
        $before = $this->totals();

        self::assertSame([200, 'charged'], $this->answer($this->charge($key, 'tok_ok')));
        self::assertSame([200, 'charged'], $this->answer($this->charge($key, 'tok_ok')));

        self::assertSame(['charges' => 1, 'chargedCents' => 4500, 'refunds' => 0, 'refundedCents' => 0], $this->changeSince($before));
    }

    public function testParallelRequestsWithOneKeyChargeOnce(): void
    {
        $key = $this->newKey();
        $before = $this->totals();

        // request() doesn't wait, so all 5 are in flight before the first answer is read.
        $responses = [];
        for ($i = 0; $i < 5; ++$i) {
            $responses[] = $this->charge($key, 'tok_ok');
        }
        foreach ($responses as $response) {
            self::assertSame([200, 'charged'], $this->answer($response));
        }

        self::assertSame(1, $this->changeSince($before)['charges']);
    }

    public function testDeclinedAndUnknownTokensDecline(): void
    {
        $before = $this->totals();

        self::assertSame([200, 'declined'], $this->answer($this->charge($this->newKey(), 'tok_declined')));
        $key = $this->newKey();
        self::assertSame([200, 'declined'], $this->answer($this->charge($key, 'tok_made_up')));
        // The first answer stays, whatever the repeat sends.
        self::assertSame([200, 'declined'], $this->answer($this->charge($key, 'tok_ok')));
        self::assertSame([200, 'declined'], $this->answer($this->close($key)));

        self::assertSame(0, $this->changeSince($before)['charges']);
    }

    public function testSlowTokenAnswersAfterTwoSeconds(): void
    {
        $start = microtime(true);

        self::assertSame([200, 'charged'], $this->answer($this->charge($this->newKey(), 'tok_slow')));
        self::assertGreaterThanOrEqual(2.0, microtime(true) - $start);
    }

    public function testTimeoutTokenChargesBeforeItAnswers(): void
    {
        $key = $this->newKey();

        try {
            $this->charge($key, 'tok_timeout', ['max_duration' => 1])->getStatusCode();
            self::fail('The answer should take longer than one second.');
        } catch (TransportException) {
        }

        self::assertSame([200, 'charged'], $this->answer($this->close($key)));
    }

    public function testLostTokenChargesAndAnswersAnError(): void
    {
        $key = $this->newKey();
        $before = $this->totals();

        self::assertSame(500, $this->charge($key, 'tok_lost')->getStatusCode());

        self::assertSame(1, $this->changeSince($before)['charges']);
        self::assertSame([200, 'charged'], $this->answer($this->close($key)));
        self::assertSame([200, 'charged'], $this->answer($this->charge($key, 'tok_lost')));
    }

    public function testClosedKeyIsRefusedWhenTheChargeArrivesLate(): void
    {
        $key = $this->newKey();
        $before = $this->totals();

        $late = $this->charge($key, 'tok_late');
        // Nothing is sent until the client is asked to work, so give it half a second
        // without waiting for the answer.
        foreach ($this->http->stream($late, 0.5) as $chunk) {
            if ($chunk->isTimeout()) {
                break;
            }
        }

        self::assertSame([200, 'closed'], $this->answer($this->close($key)));
        self::assertSame([409, 'closed'], $this->answer($late));
        self::assertSame([200, 'closed'], $this->answer($this->close($key)));
        self::assertSame(0, $this->changeSince($before)['charges']);
    }

    public function testClosingAChargedKeySaysCharged(): void
    {
        $key = $this->newKey();
        $this->answer($this->charge($key, 'tok_ok'));

        self::assertSame([200, 'charged'], $this->answer($this->close($key)));
    }

    public function testRepeatedRefundKeyRefundsOnce(): void
    {
        $chargeKey = $this->newKey();
        $refundKey = $this->newKey();
        $this->answer($this->charge($chargeKey, 'tok_ok'));
        $before = $this->totals();

        self::assertSame(200, $this->refund($refundKey, $chargeKey)->getStatusCode());
        self::assertSame(200, $this->refund($refundKey, $chargeKey)->getStatusCode());
        self::assertSame(409, $this->refund($this->newKey(), $chargeKey)->getStatusCode());

        self::assertSame(['charges' => 0, 'chargedCents' => 0, 'refunds' => 1, 'refundedCents' => 4500], $this->changeSince($before));
    }

    public function testOnlyAChargeCanBeRefunded(): void
    {
        $declined = $this->newKey();
        $this->answer($this->charge($declined, 'tok_declined'));

        self::assertSame(404, $this->refund($this->newKey(), $this->newKey())->getStatusCode());
        self::assertSame(404, $this->refund($this->newKey(), $declined)->getStatusCode());
    }

    private function newKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function charge(string $key, string $token, array $options = []): ResponseInterface
    {
        return $this->http->request('POST', '/charges', [
            'json' => ['key' => $key, 'amountCents' => 4500, 'token' => $token],
        ] + $options);
    }

    private function close(string $key): ResponseInterface
    {
        return $this->http->request('POST', '/charges/close', ['json' => ['key' => $key]]);
    }

    private function refund(string $refundKey, string $chargeKey): ResponseInterface
    {
        return $this->http->request('POST', '/refunds', [
            'json' => ['key' => $refundKey, 'chargeKey' => $chargeKey, 'amountCents' => 4500],
        ]);
    }

    /**
     * @return array{int, string} HTTP status and the "status" field of the body.
     */
    private function answer(ResponseInterface $response): array
    {
        // false: don't throw on 4xx and 5xx.
        return [$response->getStatusCode(), $response->toArray(false)['status']];
    }

    /**
     * @return array<string, int>
     */
    private function totals(): array
    {
        return $this->http->request('GET', '/totals')->toArray();
    }

    /**
     * @param array<string, int> $before
     *
     * @return array<string, int>
     */
    private function changeSince(array $before): array
    {
        $change = [];
        foreach ($this->totals() as $name => $value) {
            $change[$name] = $value - $before[$name];
        }

        return $change;
    }
}
