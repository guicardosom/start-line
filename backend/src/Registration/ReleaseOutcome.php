<?php

namespace App\Registration;

enum ReleaseOutcome
{
    case Released;
    case NotActive;
    case NotFound;
}
