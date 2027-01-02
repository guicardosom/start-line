<?php

namespace App\Registration;

final readonly class PayResult
{
    /**
     * The registration ID is set for Confirmed, and null for everything else.
     */
    public function __construct(
        public PayOutcome $outcome,
        public ?int $registrationId = null,
    ) {
    }
}
