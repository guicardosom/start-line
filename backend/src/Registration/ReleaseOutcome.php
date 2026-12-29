<?php

namespace App\Registration;

/**
 * Purpose: What a request to release a hold led to. NotFound also covers a hold that
 * belongs to someone else.
 */
enum ReleaseOutcome
{
    case Released;
    case NotActive;
    case NotFound;
}
