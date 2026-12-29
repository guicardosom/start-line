<?php

namespace App\Tests\Shared;

use App\Tests\Support\DatabaseTestCase;

/**
 * Purpose: Tests the health check and the request ID header.
 */
final class HealthTest extends DatabaseTestCase
{
    public function testHealthReportsDatabase(): void
    {
        $this->client->request('GET', '/health');
        self::assertResponseStatusCodeSame(200);
        self::assertJsonStringEqualsJsonString('{"status":"ok"}', $this->client->getResponse()->getContent());
    }

    public function testEveryResponseHasARequestId(): void
    {
        $this->client->request('GET', '/health');
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $this->client->getResponse()->headers->get('X-Request-Id'));
    }
}
