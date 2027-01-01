<?php

namespace App\Registration;

/**
 * What a request to start a payment led to. NotFound also covers an order that belongs to
 * someone else.
 */
enum CheckoutOutcome
{
    case Started;
    // The order already has this payment. It may be pending, paid or failed.
    case Existing;
    case NotFound;
    case HoldNotActive;
    case AlreadyRegistered;
    // Another checkout is paying for the same person and distance (D-24).
    case RegistrationInProgress;
    // The request key belongs to another order's payment.
    case KeyReused;
}
