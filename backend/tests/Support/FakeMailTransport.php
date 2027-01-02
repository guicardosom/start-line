<?php

namespace App\Tests\Support;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Sends nothing. Records each attempt, and throws what the test asks for.
 */
final class FakeMailTransport implements TransportInterface
{
    /** @var list<Email> Every attempt, also the ones that threw. */
    public array $attempts = [];

    /** @var array<string, \Throwable> Recipient => what sending to them throws. */
    public array $failures = [];

    /** Thrown for everyone else. */
    public ?\Throwable $failure = null;

    /** @var (\Closure(): void)|null Called during each attempt, before the answer. */
    public ?\Closure $beforeAnswer = null;

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        \assert($message instanceof Email);
        $this->attempts[] = $message;
        if (null !== $this->beforeAnswer) {
            ($this->beforeAnswer)();
        }
        $failure = $this->failures[$message->getTo()[0]->getAddress()] ?? $this->failure;
        if (null !== $failure) {
            throw $failure;
        }

        return new SentMessage($message, $envelope ?? Envelope::create($message));
    }

    /**
     * @return list<string> Of every attempt, in order.
     */
    public function recipients(): array
    {
        return array_map(fn (Email $email): string => $email->getTo()[0]->getAddress(), $this->attempts);
    }

    public function __toString(): string
    {
        return 'fake://';
    }
}
