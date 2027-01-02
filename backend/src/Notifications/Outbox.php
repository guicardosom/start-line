<?php

namespace App\Notifications;

use App\Shared\Backlog;
use App\Shared\RequestIdSubscriber;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Emails waiting to be sent, in outbox_emails.
 */
final class Outbox
{
    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
        private readonly RequestIdSubscriber $requestIds,
    ) {
    }

    /**
     * Saves an email to be sent later. Nothing is sent here.
     *
     * Call it in the transaction that makes the email true, so that neither can be saved
     * without the other.
     */
    public function queue(#[\SensitiveParameter] string $recipient, #[\SensitiveParameter] string $subject, #[\SensitiveParameter] string $body): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO outbox_emails (recipient, subject, body, status, request_id, created_at, next_attempt_at)
                VALUES (:recipient, :subject, :body, 'pending', :request_id, :now, :now);
                SQL,
            [
                'recipient' => $recipient,
                'subject' => $subject,
                'body' => $body,
                'request_id' => $this->requestIds->currentRequestId(),
                'now' => $this->clock->now()->format('Y-m-d\TH:i:s.uP'),
            ],
        );
    }

    /**
     * Emails still to be sent, for the logs (NFR-12). Refused ones are in refusedBacklog().
     */
    public function backlog(): Backlog
    {
        return $this->backlogOf('pending');
    }

    /**
     * Emails that wait for a person, for the logs (NFR-12).
     */
    public function refusedBacklog(): Backlog
    {
        return $this->backlogOf('refused');
    }

    private function backlogOf(string $status): Backlog
    {
        return Backlog::fromRow($this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    count(*) AS count,
                    min(created_at) AS oldest
                FROM outbox_emails
                WHERE status = :status;
                SQL,
            ['status' => $status],
        ), $this->clock->now());
    }
}
