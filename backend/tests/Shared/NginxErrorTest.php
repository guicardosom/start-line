<?php

namespace App\Tests\Shared;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * nginx answers some requests itself, before Symfony runs, so this goes over HTTP to the
 * running stack. Nothing reaches the app or a database.
 */
final class NginxErrorTest extends TestCase
{
    public function testABodyTooLargeForNginxGetsAJsonError(): void
    {
        $response = HttpClient::create()->request('POST', 'http://nginx/accounts', [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => str_repeat('a', 2_000_000),
        ]);

        self::assertSame(413, $response->getStatusCode());
        self::assertSame(['application/json'], $response->getHeaders(false)['content-type']);
        self::assertSame('{"error":"payload_too_large"}', $response->getContent(false));
    }
}
