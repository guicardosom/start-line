<?php

namespace App\Events;

/**
 * Purpose: One event in the public list. The property names are the JSON field names.
 */
final readonly class EventSummary
{
    /**
     * Dates are YYYY-MM-DD and times ISO 8601 in UTC.
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $location,
        public string $eventDate,
        public string $timeZone,
        public string $opensAt,
        public string $closesAt,
    ) {
    }
}
