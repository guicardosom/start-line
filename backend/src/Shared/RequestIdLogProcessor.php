<?php

namespace App\Shared;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;

/**
 * Purpose: Adds the request ID to log records. The attribute plugs it into every logger,
 * without configuration.
 * Implements: NFR-12
 */
#[AsMonologProcessor]
final class RequestIdLogProcessor
{
    /**
     * Purpose: Receive the holder of the current request ID.
     */
    public function __construct(private readonly RequestIdSubscriber $requestIds)
    {
    }

    /**
     * Purpose: Tag a record with the current request's ID.
     *
     * @param LogRecord $record The record about to be written.
     *
     * @return LogRecord The same record; unchanged outside a request.
     */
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
