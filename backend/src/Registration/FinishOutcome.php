<?php

namespace App\Registration;

/**
 * How a payment ended for the runner.
 */
enum FinishOutcome
{
    case Confirmed;
    // Charged after the hold ended, and no spot was left. The refund is saved, and may not
    // have been sent yet (SYS-4).
    case Refunded;
    // Never charged, so the runner can try again while the hold lasts (RUN-5).
    case Failed;
}
