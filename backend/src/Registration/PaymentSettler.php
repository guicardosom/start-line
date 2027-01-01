<?php

namespace App\Registration;

use App\Payments\Payment;
use App\Payments\PaymentProvider;
use App\Payments\PaymentStore;
use App\Payments\ProviderUnavailable;
use App\Shared\RequestIdSubscriber;
use Psr\Log\LoggerInterface;

/**
 * Finds out what happened to payments whose result never arrived, for example because the
 * provider's answer was lost or the app crashed (D-19, D-22).
 */
final class PaymentSettler
{
    public function __construct(
        private readonly PaymentStore $payments,
        private readonly PaymentProvider $provider,
        private readonly RegistrationFinisher $finisher,
        private readonly RequestIdSubscriber $requestIds,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Asks the provider to close each payment that is due, and finishes it with the answer
     * (NFR-3).
     *
     * A payment that can't be settled is logged, and is due again in 30 seconds. If the
     * provider gives no answer, the call ends there: with the provider down, every other
     * payment would cost seconds too. The next call starts with those others, because the one
     * that failed is then behind them.
     *
     * Concurrency: Call outside a transaction. Safe to run in several workers, and to kill at
     * any point: claimDue() gives them different payments, and close() and finish() can both
     * be repeated.
     *
     * @see \App\Tests\Payments\PaymentStoreTest::testASecondWorkerClaimsAnotherPaymentWithoutWaiting()
     * @see \App\Tests\Registration\PaymentSettlerTest::testCrashBetweenChargeAndRecord()
     *
     * @param (\Closure(): bool)|null $shouldStop Asked before each payment; true ends the call early.
     *
     * @return int How many were settled.
     *
     * @throws \Throwable If the database can't be queried.
     */
    public function settleDue(?\Closure $shouldStop = null): int
    {
        $settled = 0;
        while (null === $shouldStop || !$shouldStop()) {
            $payment = $this->payments->claimDue();
            if (null === $payment) {
                break;
            }

            try {
                if ($this->requestIds->runAs($payment->requestId, fn (): bool => $this->settle($payment))) {
                    ++$settled;
                }
            } catch (ProviderUnavailable) {
                break; // settle() has logged it.
            }
        }

        return $settled;
    }

    /**
     * @return bool False if it failed in a way that says nothing about the other payments.
     *
     * @throws ProviderUnavailable If the provider gave no answer.
     */
    private function settle(Payment $payment): bool
    {
        try {
            $outcome = $this->finisher->finish($payment, $this->provider->close($payment->requestKey));
            $this->logger->info('Settled a payment', ['payment_id' => $payment->id, 'outcome' => $outcome->name]);

            return true;
        } catch (ProviderUnavailable $e) {
            $this->logger->warning('No answer about a pending payment', ['payment_id' => $payment->id, 'exception' => $e]);

            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Could not settle a payment', ['payment_id' => $payment->id, 'exception' => $e]);

            return false;
        }
    }
}
