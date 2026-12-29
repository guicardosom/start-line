<?php

namespace App\Registration;

final readonly class HoldResult
{
    /**
     * The hold is set for Created and Existing, and null for everything else.
     */
    public function __construct(
        public HoldOutcome $outcome,
        public ?HoldView $hold = null,
    ) {
    }
}
