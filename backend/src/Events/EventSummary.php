<?php

namespace App\Events;

/**
 * Purpose: One event in the public list. The property names are the JSON field names.
 */
final readonly class EventSummary
{
    /**
     * Purpose: Describe one event.
     *
     * @param int    $id        The event ID.
     * @param string $name      Event name.
     * @param string $location  Where it takes place.
     * @param string $eventDate Race day, as YYYY-MM-DD.
     * @param string $timeZone  The event's IANA time zone, such as "America/Toronto".
     * @param string $opensAt   When registration opens: ISO 8601, in UTC.
     * @param string $closesAt  When it closes: ISO 8601, in UTC.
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
