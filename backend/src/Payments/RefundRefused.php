<?php

namespace App\Payments;

/**
 * The provider answered that it won't make this refund. Unlike ProviderUnavailable, that is a
 * definite answer, and it says nothing about other refunds.
 */
final class RefundRefused extends \RuntimeException
{
}
