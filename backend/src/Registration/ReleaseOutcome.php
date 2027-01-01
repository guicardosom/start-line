<?php

namespace App\Registration;

/**
 * What a request to release a hold led to. NotFound also covers a hold that belongs to
 * someone else.
 */
enum ReleaseOutcome
{
    case Released;
    case NotActive;
    // The charge may still succeed, so the spot is kept for it (D-16).
    case PaymentPending;
    case NotFound;
}
