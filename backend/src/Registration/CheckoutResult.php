<?php

namespace App\Registration;

use App\Payments\Payment;

final readonly class CheckoutResult
{
    /**
     * The payment is set for Started and Existing, and null for everything else.
     */
    public function __construct(
        public CheckoutOutcome $outcome,
        public ?Payment $payment = null,
    ) {
    }
}
