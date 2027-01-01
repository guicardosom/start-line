<?php

namespace App\Registration;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lets the concurrency tests start payments from separate processes.
 *
 * Standard input is the JSON body of a payment request, plus "requestKey".
 *
 * Security: The key and the participant aren't arguments, because Symfony logs the whole
 * command line when a command fails.
 */
#[AsCommand(name: 'app:order:pay', description: 'Start a payment for an order and print the outcome')]
final class PayOrderCommand
{
    public function __construct(private readonly CheckoutService $checkout)
    {
    }

    public function __invoke(OutputInterface $output, #[Argument] int $accountId, #[Argument] int $orderId): int
    {
        $data = json_decode(stream_get_contents(\STDIN), true);
        $participant = \is_array($data) ? ParticipantDetails::fromArray($data) : null;
        $requestKey = $data['requestKey'] ?? null;
        if (null === $participant || !\is_string($requestKey)) {
            $output->writeln('Invalid input');

            return Command::INVALID;
        }

        $output->writeln($this->checkout->start($accountId, $orderId, $participant, $requestKey)->outcome->name);

        return Command::SUCCESS;
    }
}
