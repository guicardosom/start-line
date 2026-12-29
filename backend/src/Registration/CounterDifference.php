<?php

namespace App\Registration;

/**
 * Purpose: One distance whose counter disagrees with its holds.
 */
final class CounterDifference
{
    /**
     * Purpose: Describe one difference.
     *
     * @param int $distanceId The distance.
     * @param int $counter    Its spots_taken.
     * @param int $actual     Its number of active holds.
     */
    public function __construct(
        public readonly int $distanceId,
        public readonly int $counter,
        public readonly int $actual,
    ) {
    }
}
