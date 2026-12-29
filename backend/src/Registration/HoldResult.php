<?php

namespace App\Registration;

/**
 * Purpose: The outcome of startHold() and, when there is one, the hold.
 */
final readonly class HoldResult
{
    /**
     * Purpose: Pair an outcome with its hold.
     *
     * @param HoldOutcome   $outcome What happened.
     * @param HoldView|null $hold    Set for Created and Existing, null for everything else.
     */
    public function __construct(
        public HoldOutcome $outcome,
        public ?HoldView $hold = null,
    ) {
    }
}
