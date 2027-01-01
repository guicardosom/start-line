<?php

namespace App\Tests\Support;

use App\Payments\PaymentProvider;
use App\Payments\ProviderResult;
use App\Payments\ProviderUnavailable;
use App\Payments\RefundRefused;

/**
 * The provider in tests: services.yaml uses it when APP_ENV=test. Like the stand-in, it
 * remembers each key's first result, but only in this object.
 *
 * Tests that start other processes control it with environment variables:
 * FAKE_PAYMENTS_FILE gets one line for each charge() and refund() call, its request key,
 * FAKE_PAYMENTS_UNREACHABLE has the same effect as $unreachable, and FAKE_PAYMENTS_KILL ends
 * the process once charge() or refund() has done its work, before anyone hears the answer.
 */
final class FakePaymentProvider implements PaymentProvider
{
    /** What a new request key gets when it is charged. */
    public ProviderResult $result = ProviderResult::Charged;

    /** Calls throw before anything happens, as when the provider is down. */
    public bool $unreachable = false;

    /** @var list<string> Request keys that get no answer, while the others do. */
    public array $unreachableKeys = [];

    /** @var list<string> Charge keys whose refunds are refused. */
    public array $refusedChargeKeys = [];

    /** charge() and refund() do their work and then throw, as when the answer is lost. */
    public bool $losesAnswer = false;

    /** Runs in the middle of charge(), as if something else happened during the call. */
    public ?\Closure $duringCharge = null;

    /** Runs in every close() and refund() call, for example to let time pass. */
    public ?\Closure $beforeAnswer = null;

    /** @var list<array{key: string, amountCents: int, token: string}> Every charge() call. */
    public array $charges = [];

    /** @var list<string> The key of every close() call. */
    public array $closes = [];

    /** @var list<array{key: string, chargeKey: string, amountCents: int}> Every refund() call. */
    public array $refunds = [];

    /** @var array<string, ProviderResult> Request key => its first result. */
    public array $results = [];

    public function charge(#[\SensitiveParameter] string $requestKey, int $amountCents, #[\SensitiveParameter] string $token): ProviderResult
    {
        $this->charges[] = ['key' => $requestKey, 'amountCents' => $amountCents, 'token' => $token];
        $this->writeToFile($requestKey);
        if (null !== $this->duringCharge) {
            ($this->duringCharge)();
        }
        $this->failIf($this->unreachable || false !== getenv('FAKE_PAYMENTS_UNREACHABLE'));
        $this->results[$requestKey] ??= $this->result;
        $this->killIfAsked();
        $this->failIf($this->losesAnswer);

        return $this->results[$requestKey];
    }

    public function close(#[\SensitiveParameter] string $requestKey): ProviderResult
    {
        $this->closes[] = $requestKey;
        $this->runBeforeAnswer();
        $this->failIf($this->unreachable || \in_array($requestKey, $this->unreachableKeys, true));

        return $this->results[$requestKey] ??= ProviderResult::NeverCharged;
    }

    public function refund(#[\SensitiveParameter] string $refundKey, #[\SensitiveParameter] string $chargeKey, int $amountCents): void
    {
        $this->refunds[] = ['key' => $refundKey, 'chargeKey' => $chargeKey, 'amountCents' => $amountCents];
        $this->writeToFile($refundKey);
        $this->runBeforeAnswer();
        $this->failIf($this->unreachable || \in_array($refundKey, $this->unreachableKeys, true));
        if (\in_array($chargeKey, $this->refusedChargeKeys, true)) {
            throw new RefundRefused('The fake provider was told to refuse.');
        }
        $this->killIfAsked();
        $this->failIf($this->losesAnswer);
    }

    private function runBeforeAnswer(): void
    {
        if (null !== $this->beforeAnswer) {
            ($this->beforeAnswer)();
        }
    }

    private function writeToFile(string $key): void
    {
        $file = getenv('FAKE_PAYMENTS_FILE');
        if (false !== $file) {
            // FILE_APPEND and LOCK_EX keep lines from several processes whole.
            file_put_contents($file, $key."\n", \FILE_APPEND | \LOCK_EX);
        }
    }

    private function killIfAsked(): void
    {
        if (false !== getenv('FAKE_PAYMENTS_KILL')) {
            // SIGKILL can't be caught: no "finally" block and no shutdown code runs.
            posix_kill(getmypid(), \SIGKILL);
        }
    }

    private function failIf(bool $fail): void
    {
        if ($fail) {
            throw new ProviderUnavailable('The fake provider was told not to answer.');
        }
    }
}
