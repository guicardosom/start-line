<?php

namespace App\Registration;

use App\Payments\PaymentStore;
use App\Payments\RefundService;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Looks for payments and registrations that don't match, and for refused refunds (NFR-3, D-24).
 *
 * It prints their IDs and repairs nothing. Exit code 1 means there is a problem.
 */
#[AsCommand(name: 'app:payments:check', description: 'Check that payments, refunds and registrations agree')]
final class PaymentCheckCommand
{
    public function __construct(
        private readonly Connection $db,
        private readonly PaymentStore $payments,
        private readonly RefundService $refunds,
    ) {
    }

    /**
     * Concurrency: It reads everything in one REPEATABLE READ transaction, so a payment that
     * finishes between two queries isn't reported.
     *
     * @see \App\Tests\Registration\RegistrationFinisherTest::testPaymentCheckIsNotFooledByAPaymentFinishedWhileItRuns()
     */
    public function __invoke(OutputInterface $output): int
    {
        $problems = $this->db->transactional(function (): array {
            // Every query sees the database as it was at the first one.
            $this->db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

            return $this->problems();
        });

        foreach ($problems as $problem) {
            $output->writeln($problem);
        }

        return [] === $problems ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return list<string>
     */
    private function problems(): array
    {
        $paid = $this->payments->paidWithoutRefund();
        $pending = $this->payments->pending();
        // Order ID => status. An order has one participant, so at most one registration (D-10).
        $registrations = $this->db->fetchAllKeyValue(
            <<<'SQL'
                SELECT
                    order_id,
                    status
                FROM registrations
                ORDER BY order_id;
                SQL,
        );

        $problems = [];
        foreach ($paid as $orderId => $paymentId) {
            if ('confirmed' !== ($registrations[$orderId] ?? null)) {
                $problems[] = sprintf('Payment %d: paid, without a confirmed registration or a refund', $paymentId);
            }
        }
        foreach ($registrations as $orderId => $status) {
            if ('pending' === $status && !isset($pending[$orderId])) {
                $problems[] = sprintf('Order %d: pending registration without a pending payment', $orderId);
            }
        }
        foreach ($pending as $orderId => $paymentId) {
            if ('pending' !== ($registrations[$orderId] ?? null)) {
                $problems[] = sprintf('Payment %d: pending, without a pending registration', $paymentId);
            }
        }
        // The runner is still owed the money, and only a person can get it moving.
        foreach ($this->refunds->refused() as $refundId => $paymentId) {
            $problems[] = sprintf('Refund %d: refused by the provider, for payment %d', $refundId, $paymentId);
        }

        return $problems;
    }
}
