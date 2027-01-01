<?php

namespace App\Notifications;

use App\Shared\RequestIdSubscriber;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

/**
 * Sends the emails that Outbox saved.
 *
 * Security: Exceptions from the mailer can quote the recipient, so only their class is logged
 * (NFR-11).
 */
final class OutboxSender
{
    private const FROM = 'no-reply@start-line.example';

    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
        private readonly TransportInterface $transport,
        private readonly RequestIdSubscriber $requestIds,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Sends every email that is due when the call starts, the longest waiting first (NFR-9).
     *
     * An email that fails is logged, and is due again after 15 seconds, then 30, 60, and so on
     * up to 5 minutes. If the server refuses one, the method carries on with the next. If the
     * server can't be reached, it returns, because the others would fail too.
     *
     * Concurrency: Call outside a transaction. Workers running at the same time claim different
     * emails. An email is sent twice if a worker dies between sending it and saving that, or if
     * sending takes longer than the wait before its next attempt (D-8).
     *
     * @see \App\Tests\Notifications\OutboxSenderTest::testASecondWorkerClaimsAnotherEmailWithoutWaiting()
     * @see \App\Tests\Notifications\OutboxSenderTest::testCrashAfterSendingSendsItAgain()
     *
     * @param (\Closure(): bool)|null $shouldStop Asked before each email; true ends the call early.
     *
     * @return int How many were sent.
     *
     * @throws \Throwable If the database can't be queried.
     */
    public function sendDue(?\Closure $shouldStop = null): int
    {
        // Fixed for the whole call, so that it tries each email once at most and always ends.
        $dueBy = $this->clock->now();
        $sent = 0;
        try {
            while (null === $shouldStop || !$shouldStop()) {
                $email = $this->claimDue($dueBy);
                if (null === $email) {
                    break;
                }

                try {
                    if ($this->requestIds->runAs($email['request_id'], fn (): bool => $this->send($email))) {
                        ++$sent;
                    }
                } catch (TransportExceptionInterface) {
                    break; // send() has logged it.
                }
            }
        } finally {
            // The transport keeps its connection open. By the next round the server may have
            // closed it, and we would only find out by failing to send an email.
            if ($this->transport instanceof SmtpTransport) {
                $this->transport->stop();
            }
        }

        return $sent;
    }

    /**
     * @param array{id: int, recipient: string, subject: string, body: string, attempts: int, request_id: string|null} $email
     *
     * @return bool False if it failed in a way that says nothing about the other emails.
     *
     * @throws TransportExceptionInterface If the server can't be reached.
     */
    private function send(#[\SensitiveParameter] array $email): bool
    {
        $context = ['email_id' => $email['id'], 'attempt' => $email['attempts']];
        try {
            $this->transport->send((new Email())
                ->from(self::FROM)
                ->to($email['recipient'])
                ->subject($email['subject'])
                ->text($email['body']));
            // Only now. Marked before sending, a crash in between would lose the email.
            $this->markSent($email['id']);
            $this->logger->info('Sent an email', $context);

            return true;
        } catch (TransportExceptionInterface $e) {
            $context['exception_class'] = $e::class;
            if ($this->isRefusal($e)) {
                $this->logger->warning('The mail server refused an email', $context + ['smtp_code' => $e->getCode()]);

                return false;
            }
            $this->logger->warning('Could not reach the mail server', $context);

            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Could not send an email', $context + ['exception_class' => $e::class]);

            return false;
        }
    }

    /**
     * Whether the server answered about this email, and still takes others.
     */
    private function isRefusal(TransportExceptionInterface $e): bool
    {
        // Symfony also throws this exception when the connection was closed before an answer
        // came, with code 0. And 421 is how a server says that it is closing the connection.
        return $e instanceof UnexpectedResponseException && !\in_array($e->getCode(), [0, 421], true);
    }

    /**
     * Takes the pending email that has been due the longest, counts the attempt and puts off the
     * next one. One statement, so it is committed before the email is sent.
     *
     * @return array{id: int, recipient: string, subject: string, body: string, attempts: int, request_id: string|null}|null
     *         Null if none was due by then.
     */
    private function claimDue(\DateTimeImmutable $dueBy): ?array
    {
        // In an UPDATE, "attempts" on the right is the old value: 0 before the first attempt.
        // The inner LEAST keeps the power from overflowing.
        $email = $this->db->fetchAssociative(
            <<<'SQL'
                UPDATE outbox_emails
                SET attempts = attempts + 1,
                    next_attempt_at = CAST(:now AS TIMESTAMPTZ) + make_interval(secs => LEAST(15 * 2 ^ LEAST(attempts, 10), 300))
                WHERE id = (
                    SELECT
                        id
                    FROM outbox_emails
                    WHERE status = 'pending'
                        AND next_attempt_at <= :due_by
                    ORDER BY next_attempt_at, id
                    LIMIT 1
                    FOR UPDATE SKIP LOCKED
                )
                RETURNING id, recipient, subject, body, attempts, request_id;
                SQL,
            [
                'now' => $this->timestamp($this->clock->now()),
                'due_by' => $this->timestamp($dueBy),
            ],
        );

        return false === $email ? null : $email;
    }

    private function markSent(int $id): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                UPDATE outbox_emails
                SET status = 'sent',
                    sent_at = :now
                WHERE id = :id
                    AND status = 'pending';
                SQL,
            ['id' => $id, 'now' => $this->timestamp($this->clock->now())],
        );
    }

    private function timestamp(\DateTimeImmutable $time): string
    {
        return $time->format('Y-m-d\TH:i:s.uP');
    }
}
