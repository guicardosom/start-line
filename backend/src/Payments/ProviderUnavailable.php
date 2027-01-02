<?php

namespace App\Payments;

/**
 * The provider gave no usable answer. The request may still have been carried out, so this
 * is never a failed payment (D-19).
 */
final class ProviderUnavailable extends \RuntimeException
{
}
