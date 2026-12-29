<?php

namespace App\Tests\Shared;

use App\Tests\Support\DatabaseTestCase;
use Monolog\Handler\TestHandler;

/**
 * Purpose: Tests that log records carry the request ID (NFR-12).
 */
final class RequestIdLogTest extends DatabaseTestCase
{
    public function testLogRecordsCarryTheRequestId(): void
    {
        $this->client->request('GET', '/health');

        // An in-memory handler, configured for tests in config/packages/monolog.yaml.
        /** @var TestHandler $logs */
        $logs = static::getContainer()->get('monolog.handler.test');
        $requestId = $this->client->getResponse()->headers->get('X-Request-Id');

        self::assertNotNull($requestId);
        self::assertNotEmpty($logs->getRecords());
        foreach ($logs->getRecords() as $record) {
            self::assertSame($requestId, $record->extra['request_id'] ?? null, $record->message);
        }
    }
}
