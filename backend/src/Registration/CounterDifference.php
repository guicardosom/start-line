<?php

namespace App\Registration;

/**
 * A distance whose spots_taken ($counter) differs from its active holds plus
 * confirmed registrations ($actual).
 */
final class CounterDifference
{
    public function __construct(
        public readonly int $distanceId,
        public readonly int $counter,
        public readonly int $actual,
    ) {
    }
}
