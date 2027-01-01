<?php

namespace App\Registration;

/**
 * What a request to pay led to. NotFound also covers an order that belongs to someone else.
 */
enum PayOutcome
{
    case Confirmed;
    // No result yet, or it couldn't be saved: the runner may or may not have been charged (D-19).
    case Pending;
    // Not charged. A new request key can try again while the hold lasts (RUN-5).
    case Failed;
    // Charged after the hold ended, and no spot was left (SYS-4).
    case Refunded;
    case HoldNotActive;
    case AlreadyRegistered;
    // Another checkout is paying for the same person and distance (D-24).
    case RegistrationInProgress;
    // The request key belongs to another order's payment.
    case KeyReused;
    case NotFound;
}
