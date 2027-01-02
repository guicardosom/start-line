<?php

namespace App\Payments;

/**
 * The values of payments.status (ck_payments_status_valid).
 */
enum PaymentStatus: string
{
    // No result yet: the runner may or may not have been charged (D-19).
    case Pending = 'pending';
    case Paid = 'paid';
    case Failed = 'failed';
}
