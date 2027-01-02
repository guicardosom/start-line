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
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Sends the emails that Outbox saved.
 *
 * Security: Exceptions from the mailer can quote the recipient, so only their class is logged
 * (NFR-11).
 */
final class OutboxSender
{
    private const FROM = 'no-reply@start-line.example';
    // Back from now: an email saved before that is given up at its next temporary refusal.
    private const RETRY_REFUSED_FOR = '-24 hours';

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
     * up to 5 minutes. If the server refuses one, the method carries on with the next. The
     * refused one becomes refused if the server means it for good, or if the email is over a day
     * old (D-27). So does one whose address Symfony itself rejects, because it can never be sent.
     * If the server can't be reached, the method returns, because the others would fail too.
     *
     * Concurrency: Call outside a transaction. Workers running at the same time claim different
     * emails. An email is sent twice (D-8) if, after the server took it, the worker dies, the
     * server's confirmation doesn't arrive, or saving that it was sent fails. The same happens
     * with two workers if sending takes longer than the wait before the next attempt.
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
        // Otherwise an idle worker would connect to the mail server every 5 seconds.
        if (!$this->isAnyDue($dueBy)) {
            return 0;
        }

        $sent = 0;
        try {
            // Connects before each claim, and not only the first, because Symfony closes the
            // connection after 100 emails. So a server that turns us away costs no email an
            // attempt, and its answer isn't taken for a refusal of an email.
            while ((null === $shouldStop || !$shouldStop()) && $this->connect()) {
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
     * Does nothing if the connection is open already.
     *
     * @return bool False if the server can't be reached, or doesn't let us in.
     */
    private function connect(): bool
    {
        if (!$this->transport instanceof SmtpTransport) {
            return true;
        }

        try {
            $this->transport->start();

            return true;
        } catch (\Throwable $e) {
            // The code is 0 if the server didn't answer.
            $this->logger->warning('Could not reach the mail server', ['exception_class' => $e::class, 'smtp_code' => $e->getCode()]);

            return false;
        }
    }

    /**
     * @param array{id: int, recipient: string, subject: string, body: string, attempts: int, request_id: string|null, created_at: string} $email
     *
     * @return bool False if it failed in a way that says nothing about the other emails.
     *
     * @throws TransportExceptionInterface If the server can't be reached.
     */
    private function send(#[\SensitiveParameter] array $email): bool
    {
        $context = ['email_id' => $email['id'], 'attempt' => $email['attempts']];
        try {
            try {
                $this->transport->send((new Email())
                    ->from(self::FROM)
                    ->to($email['recipient'])
                    ->subject($email['subject'])
                    ->text($email['body']));
            } catch (UnexpectedResponseException $e) {
                if (!$this->isRefusal($e)) {
                    throw $e;
                }
                $this->handleRefusal($email, $e, $context);

                return false;
            } catch (RfcComplianceException $e) {
                // Thrown while building the email. Signup accepts some addresses that Symfony's
                // mailer doesn't, such as one with two dots in a row.
                $this->markRefused($email['id']);
                $this->logger->error('The mailer rejected the address of an email', $context + ['exception_class' => $e::class]);

                return false;
            }
            // Only now. Marked before sending, a crash in between would lose the email.
            $this->markSent($email['id']);
            $this->logger->info('Sent an email', $context);

            return true;
        } catch (TransportExceptionInterface $e) {
            $this->logger->warning('Could not reach the mail server', $context + ['exception_class' => $e::class]);

            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Could not send an email', $context + ['exception_class' => $e::class]);

            return false;
        }
    }

    /**
     * Gives up on the email, or leaves it pending for its next attempt (D-27).
     *
     * @param array{id: int, created_at: string} $email
     * @param array{email_id: int, attempt: int} $context
     */
    private function handleRefusal(#[\SensitiveParameter] array $email, UnexpectedResponseException $e, array $context): void
    {
        $context += ['exception_class' => $e::class, 'smtp_code' => $e->getCode()];
        // In SMTP, 5xx is for good and 4xx is for now.
        $tooOld = new \DateTimeImmutable($email['created_at']) < $this->clock->now()->modify(self::RETRY_REFUSED_FOR);
        if ($e->getCode() < 500 && !$tooOld) {
            $this->logger->warning('The mail server refused an email for now', $context);

            return;
        }

        $this->markRefused($email['id']);
        $this->logger->error('The mail server refused an email', $context);
    }

    /**
     * Whether the server answered about this email, and still takes others.
     */
    private function isRefusal(UnexpectedResponseException $e): bool
    {
        // Symfony also throws this exception when the connection was closed before an answer
        // came, with code 0. And 421 is how a server says that it is closing the connection.
        return !\in_array($e->getCode(), [0, 421], true);
    }

    private function isAnyDue(\DateTimeImmutable $dueBy): bool
    {
        return $this->db->fetchOne(
            <<<'SQL'
                SELECT
                    EXISTS (
                        SELECT
                            1
                        FROM outbox_emails
                        WHERE status = 'pending'
                            AND next_attempt_at <= :due_by
                    );
                SQL,
            ['due_by' => $this->timestamp($dueBy)],
        );
    }

    /**
     * Takes the pending email that has been due the longest, counts the attempt and puts off the
     * next one. One statement, so it is committed before the email is sent.
     *
     * @return array{id: int, recipient: string, subject: string, body: string, attempts: int, request_id: string|null, created_at: string}|null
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
                RETURNING id, recipient, subject, body, attempts, request_id, created_at;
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

    private function markRefused(int $id): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                UPDATE outbox_emails
                SET status = 'refused'
                WHERE id = :id
                    AND status = 'pending';
                SQL,
            ['id' => $id],
        );
    }

    private function timestamp(\DateTimeImmutable $time): string
    {
        return $time->format('Y-m-d\TH:i:s.uP');
    }
}
