<?php

namespace App\Tests\Payments;

use App\Payments\HttpPaymentProvider;
use App\Payments\ProviderResult;
use App\Payments\ProviderUnavailable;
use App\Payments\RefundRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * MockHttpClient answers instead of the network, a bit like a fake HttpMessageHandler in .NET.
 */
final class HttpPaymentProviderTest extends TestCase
{
    public function testChargeSendsTheKeyAmountAndTokenInTheBody(): void
    {
        $response = new MockResponse('{"status":"charged"}');

        self::assertSame(ProviderResult::Charged, $this->provider($response)->charge('key-1', 4500, 'tok_ok'));
        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame('http://payments:8080/charges', $response->getRequestUrl());
        self::assertSame('{"key":"key-1","amountCents":4500,"token":"tok_ok"}', $response->getRequestOptions()['body']);
        // The limit on the whole call, not only on silence.
        self::assertSame(5.0, (float) $response->getRequestOptions()['max_duration']);
    }

    public function testChargeMapsTheAnswers(): void
    {
        self::assertSame(ProviderResult::Declined, $this->provider(new MockResponse('{"status":"declined"}'))->charge('key-1', 4500, 'tok_ok'));
        self::assertSame(
            ProviderResult::NeverCharged,
            $this->provider(new MockResponse('{"status":"closed"}', ['http_code' => 409]))->charge('key-1', 4500, 'tok_ok'),
        );
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function unknownResults(): iterable
    {
        yield 'server error' => [new MockResponse('{"error":"lost"}', ['http_code' => 500])];
        yield 'server error with a result' => [new MockResponse('{"status":"charged"}', ['http_code' => 500])];
        yield 'timeout while connecting' => [new MockResponse('', ['error' => 'Idle timeout reached'])];
        // An empty string in the body makes MockResponse time out after the headers.
        yield 'timeout while reading' => [new MockResponse(['{"status":', ''])];
        yield 'refused connection' => [new MockResponse('', ['error' => 'Connection refused'])];
        yield 'not JSON' => [new MockResponse('<html>')];
        yield 'no status' => [new MockResponse('{"ok":true}')];
        yield 'unknown status' => [new MockResponse('{"status":"maybe"}')];
        yield 'closed without 409' => [new MockResponse('{"status":"closed"}')];
        yield '409 without closed' => [new MockResponse('{"error":"conflict"}', ['http_code' => 409])];
    }

    #[DataProvider('unknownResults')]
    public function testChargeThrowsWhenTheResultIsUnknown(MockResponse $response): void
    {
        $this->expectException(ProviderUnavailable::class);

        $this->provider($response)->charge('key-1', 4500, 'tok_ok');
    }

    public function testCloseMapsTheAnswers(): void
    {
        $response = new MockResponse('{"status":"closed"}');

        self::assertSame(ProviderResult::NeverCharged, $this->provider($response)->close('key-1'));
        self::assertSame('http://payments:8080/charges/close', $response->getRequestUrl());
        self::assertSame('{"key":"key-1"}', $response->getRequestOptions()['body']);
        self::assertSame(ProviderResult::Charged, $this->provider(new MockResponse('{"status":"charged"}'))->close('key-1'));
        self::assertSame(ProviderResult::Declined, $this->provider(new MockResponse('{"status":"declined"}'))->close('key-1'));
    }

    public function testCloseThrowsWhenTheResultIsUnknown(): void
    {
        $this->expectException(ProviderUnavailable::class);

        $this->provider(new MockResponse('', ['http_code' => 500]))->close('key-1');
    }

    public function testRefundSendsBothKeys(): void
    {
        $response = new MockResponse('{"status":"refunded"}');

        $this->provider($response)->refund('refund-1', 'key-1', 4500);

        self::assertSame('http://payments:8080/refunds', $response->getRequestUrl());
        self::assertSame('{"key":"refund-1","chargeKey":"key-1","amountCents":4500}', $response->getRequestOptions()['body']);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function unansweredRefunds(): iterable
    {
        yield 'bad request' => [new MockResponse('', ['http_code' => 400])];
        yield 'server error' => [new MockResponse('', ['http_code' => 500])];
        yield 'other success status' => [new MockResponse('', ['http_code' => 202])];
        yield 'timeout' => [new MockResponse('', ['error' => 'Idle timeout reached'])];
    }

    #[DataProvider('unansweredRefunds')]
    public function testRefundThrowsWhenItMayNotHaveHappened(MockResponse $response): void
    {
        $this->expectException(ProviderUnavailable::class);

        $this->provider($response)->refund('refund-1', 'key-1', 4500);
    }

    #[TestWith([404])] // no such charge
    #[TestWith([409])] // already refunded with another key
    public function testRefusedRefundHasItsOwnException(int $status): void
    {
        $this->expectException(RefundRefused::class);

        $this->provider(new MockResponse('', ['http_code' => $status]))->refund('refund-1', 'key-1', 4500);
    }

    private function provider(MockResponse $response): HttpPaymentProvider
    {
        return new HttpPaymentProvider(new MockHttpClient($response), 'http://payments:8080');
    }
}
