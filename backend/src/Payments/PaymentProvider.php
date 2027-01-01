<?php

namespace App\Payments;

/**
 * Everything the app asks of a payment provider (D-23).
 *
 * Concurrency: Call these with no database transaction open, because an answer can take
 * seconds.
 *
 * Security: Request keys and tokens are never logged or put into exception messages.
 * #[\SensitiveParameter] also keeps them out of the arguments PHP lists in stack traces.
 * It has to be repeated on each implementation.
 */
interface PaymentProvider
{
    /**
     * Charges once per request key: repeating a key returns its first result.
     *
     * @param string $token Stands for the runner's card. It is never stored.
     *
     * @throws ProviderUnavailable If the result is unknown: the runner may have been charged.
     */
    public function charge(#[\SensitiveParameter] string $requestKey, int $amountCents, #[\SensitiveParameter] string $token): ProviderResult;

    /**
     * Returns the final result. A key the provider never charged is refused from now on (D-19).
     *
     * @throws ProviderUnavailable If the provider couldn't be asked. The key may still be open.
     */
    public function close(#[\SensitiveParameter] string $requestKey): ProviderResult;

    /**
     * Gives the money of one charge back. Repeating a refund key never refunds twice.
     *
     * @param string $chargeKey The request key of the charge.
     *
     * @throws ProviderUnavailable If the refund isn't known to have happened. Send it again
     *                             with the same refund key.
     * @throws RefundRefused       If the provider won't make this refund: it knows no such
     *                             charge, or refunded it with another key.
     */
    public function refund(#[\SensitiveParameter] string $refundKey, #[\SensitiveParameter] string $chargeKey, int $amountCents): void;
}
