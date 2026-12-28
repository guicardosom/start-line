<?php

namespace App\Shared;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;

// The attribute is what plugs this into every logger; no configuration needed.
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
