<?php

namespace App\Payments;

/**
 * What the provider says happened to a request key. "I don't know" is not a case: that is
 * ProviderUnavailable (D-19).
 */
enum ProviderResult
{
    case Charged;
    case Declined;
    // The key was closed before any charge, so it never will be charged.
    case NeverCharged;
}
