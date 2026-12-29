<?php

namespace App\Registration;

/**
 * Purpose: What a request to hold a spot led to. A PHP enum case is a value on its own,
 * with no number behind it, unlike a C# enum.
 */
enum HoldOutcome
{
    case Created;
    case Existing;
    case SoldOut;
    case RegistrationClosed;
    case HoldExists;
    case NotFound;
}
