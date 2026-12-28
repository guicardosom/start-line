<?php

namespace App\Registration;

enum HoldOutcome
{
    case Created;
    case Existing;
    case SoldOut;
    case RegistrationClosed;
    case HoldExists;
    case NotFound;
}
