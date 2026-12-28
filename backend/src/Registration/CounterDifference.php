<?php

namespace App\Registration;

final class CounterDifference
{
    public function __construct(
        public readonly int $distanceId,
        public readonly int $counter,
        public readonly int $actual,
    ) {
    }
}
