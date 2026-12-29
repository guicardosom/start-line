<?php

namespace App\Shared;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;

/**
 * Adds the request ID to log records (NFR-12).
 *
 * The attribute plugs it into every logger, without configuration.
 */
#[AsMonologProcessor]
final class RequestIdLogProcessor
{
    public function __construct(private readonly RequestIdSubscriber $requestIds)
    {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $requestId = $this->requestIds->currentRequestId();
        if (null !== $requestId) {
            // "extra" is an array on an object; this changes the record we were given.
            $record->extra['request_id'] = $requestId;
        }

        return $record;
    }
}
