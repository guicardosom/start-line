<?php

namespace App\Payments;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Talks to the payment stand-in over HTTP (D-23).
 *
 * Anything other than an expected answer means the result is unknown.
 */
final class HttpPaymentProvider implements PaymentProvider
{
    // Seconds for a whole call. Symfony's "timeout" option only limits silence, so an
    // answer that trickles in would never hit it.
    private const MAX_SECONDS = 5;

    public function __construct(
        private readonly HttpClientInterface $client,
        #[Autowire(env: 'PAYMENT_PROVIDER_URL')]
        private readonly string $baseUrl,
    ) {
    }

    public function charge(#[\SensitiveParameter] string $requestKey, int $amountCents, #[\SensitiveParameter] string $token): ProviderResult
    {
        // A charge with a closed key gets 409.
        return $this->result('/charges', ['key' => $requestKey, 'amountCents' => $amountCents, 'token' => $token], closedStatus: 409);
    }

    public function close(#[\SensitiveParameter] string $requestKey): ProviderResult
    {
        return $this->result('/charges/close', ['key' => $requestKey], closedStatus: 200);
    }

    public function refund(#[\SensitiveParameter] string $refundKey, #[\SensitiveParameter] string $chargeKey, int $amountCents): void
    {
        [$status] = $this->post('/refunds', ['key' => $refundKey, 'chargeKey' => $chargeKey, 'amountCents' => $amountCents]);

        // No such charge, or already refunded with another key.
        if (404 === $status || 409 === $status) {
            throw new RefundRefused(sprintf('The payment provider refused a refund (HTTP %d).', $status));
        }
        if (200 !== $status) {
            throw new ProviderUnavailable(sprintf('The payment provider answered %d to a refund.', $status));
        }
    }

    /**
     * @param array<string, mixed> $body
     * @param int                  $closedStatus The status that goes with "closed" here.
     */
    private function result(string $path, #[\SensitiveParameter] array $body, int $closedStatus): ProviderResult
    {
        [$status, $content] = $this->post($path, $body);
        // json_decode() returns null for something that isn't JSON, instead of throwing.
        $answer = json_decode($content, true)['status'] ?? null;

        // Status and body must agree. A wrong guess here could mark a charged runner's
        // payment as failed.
        return match ([$status, $answer]) {
            [200, 'charged'] => ProviderResult::Charged,
            [200, 'declined'] => ProviderResult::Declined,
            [$closedStatus, 'closed'] => ProviderResult::NeverCharged,
            default => throw new ProviderUnavailable(sprintf('The payment provider gave no result (HTTP %d).', $status)),
        };
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{int, string} HTTP status and body.
     *
     * @throws ProviderUnavailable If there was no complete answer.
     */
    private function post(string $path, #[\SensitiveParameter] array $body): array
    {
        try {
            $response = $this->client->request('POST', $this->baseUrl.$path, [
                'json' => $body,
                'max_duration' => self::MAX_SECONDS,
            ]);

            // Unlike .NET's HttpClient there is nothing to await: request() returns at
            // once, and network errors are thrown here, when the answer is read.
            // false: return 4xx and 5xx bodies instead of throwing.
            return [$response->getStatusCode(), $response->getContent(false)];
        } catch (ExceptionInterface $e) {
            throw new ProviderUnavailable('The payment provider did not answer.', previous: $e);
        }
    }
}
