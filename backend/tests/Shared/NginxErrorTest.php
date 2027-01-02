<?php

namespace App\Tests\Shared;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * nginx answers some requests itself, before Symfony runs, so this goes over HTTP to the
 * running stack. Nothing reaches the app or a database.
 */
final class NginxErrorTest extends TestCase
{
    #[TestWith(['/accounts'])]
    // The payment URL has a location of its own in nginx, with its own error pages.
    #[TestWith(['/orders/1/payments'])]
    public function testABodyTooLargeForNginxGetsAJsonError(string $path): void
    {
        $response = HttpClient::create()->request('POST', 'http://nginx'.$path, [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => str_repeat('a', 2_000_000),
        ]);

        self::assertSame(413, $response->getStatusCode());
        self::assertSame(['application/json'], $response->getHeaders(false)['content-type']);
        self::assertSame('{"error":"payload_too_large"}', $response->getContent(false));
    }
}
