<?php

namespace App\Tests\Notifications;

use App\Notifications\MailTransportFactory;
use App\Notifications\Outbox;
use App\Notifications\OutboxSender;
use App\Shared\RequestIdSubscriber;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\FakeMailTransport;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Monolog\Formatter\JsonFormatter;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

final class OutboxSenderTest extends DatabaseTestCase
{
    use ClockSensitiveTrait;

    private MockClock $clock;
    private FakeMailTransport $transport;
    private OutboxSender $sender;

    /** @var list<Process> */
    private array $servers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = static::mockTime();
        $this->transport = new FakeMailTransport();
        $this->sender = $this->senderOn($this->db, $this->transport);
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop(0);
        }

        parent::tearDown();
    }

    public function testSendsAQueuedEmailOnce(): void
    {
        $this->queue('runner@example.com');

        self::assertSame(1, $this->sender->sendDue());

        $email = $this->transport->attempts[0];
        self::assertSame('runner@example.com', $email->getTo()[0]->getAddress());
        self::assertSame('no-reply@start-line.example', $email->getFrom()[0]->getAddress());
        self::assertSame('You are in', $email->getSubject());
        self::assertSame("See you there.\nBib 12", $email->getTextBody());
        self::assertSame(['sent'], $this->statuses());
        self::assertEquals($this->clock->now(), new \DateTimeImmutable($this->db->fetchOne('SELECT sent_at FROM outbox_emails')));

        $this->clock->sleep(3600);
        self::assertSame(0, $this->sender->sendDue());
        self::assertCount(1, $this->transport->attempts);
    }

    public function testFailuresWaitLongerEachTime(): void
    {
        $this->queue('runner@example.com');
        $this->transport->failure = new TransportException('made to fail');
        $this->sender->sendDue();

        foreach ([15, 30, 60, 120, 240, 300, 300] as $i => $seconds) {
            $this->clock->sleep($seconds - 1);
            $this->sender->sendDue();
            self::assertCount($i + 1, $this->transport->attempts, "Tried again before $seconds seconds.");

            $this->clock->sleep(1);
            $this->sender->sendDue();
            self::assertCount($i + 2, $this->transport->attempts, "Not tried again after $seconds seconds.");
        }

        // The wait is calculated from "attempts", which must not overflow on a hopeless email.
        $this->db->executeStatement(<<<'SQL'
            UPDATE outbox_emails
            SET attempts = 100000;
            SQL);
        $this->clock->sleep(300);
        $this->transport->failure = null;
        self::assertSame(1, $this->sender->sendDue());
    }

    public function testOneBadAddressDoesNotBlockTheRest(): void
    {
        // Symfony refuses the first address itself, and the server refuses the second.
        $this->queue('not an address', 'refused@example.com', 'runner@example.com', 'other@example.com');
        $this->transport->failures['refused@example.com'] = new UnexpectedResponseException('made to fail', 550);

        self::assertSame(2, $this->sender->sendDue());

        self::assertSame(['refused', 'refused', 'sent', 'sent'], $this->statuses());
    }

    public function testAPermanentRefusalIsNotTriedAgainUntilSomeoneSetsItBack(): void
    {
        $this->queue('refused@example.com');
        $this->transport->failure = new UnexpectedResponseException('made to fail', 550);
        self::assertSame(0, $this->sender->sendDue());
        self::assertSame(['refused'], $this->statuses());

        $this->transport->failure = null;
        $this->clock->sleep(3600);
        self::assertSame(0, $this->sender->sendDue());
        self::assertCount(1, $this->transport->attempts);

        // next_attempt_at becomes the database's time, and the test clock is ahead of it.
        $this->setBackToPending(1);
        self::assertSame(1, $this->sender->sendDue());
        self::assertSame(['sent'], $this->statuses());
        self::assertSame([1], $this->attempts());
    }

    /**
     * 4xx means "not now".
     */
    public function testATemporaryRefusalIsRetriedForADay(): void
    {
        $this->queue('later@example.com');
        $queuedAt = $this->clock->now()->modify('-1 second');
        $this->transport->failure = new UnexpectedResponseException('made to fail', 451);

        $this->sender->sendDue();
        $this->clock->sleep(14);
        $this->sender->sendDue();
        self::assertCount(1, $this->transport->attempts);
        $this->clock->sleep(1);
        $this->sender->sendDue();
        self::assertCount(2, $this->transport->attempts);

        // Exactly 24 hours old is not yet too old.
        $this->clock->modify($queuedAt->modify('+24 hours')->format('Y-m-d H:i:s.u'));
        $this->sender->sendDue();
        self::assertCount(3, $this->transport->attempts);
        self::assertSame(['pending'], $this->statuses());

        $this->clock->sleep(300);
        $this->sender->sendDue();
        self::assertSame(['refused'], $this->statuses());

        // An old email that someone sets back gets one more try.
        $this->setBackToPending(1);
        $this->sender->sendDue();
        $this->clock->sleep(3600);
        $this->sender->sendDue();
        self::assertCount(5, $this->transport->attempts);
        self::assertSame(['refused'], $this->statuses());
    }

    #[TestWith([new TransportException('made to fail')], 'no connection')]
    #[TestWith([new UnexpectedResponseException('made to fail', 0)], 'closed without an answer')]
    #[TestWith([new UnexpectedResponseException('made to fail', 421)], 'the server says it is closing')]
    public function testAnUnreachableServerNeverRefusesAnEmailHoweverOld(\Throwable $failure): void
    {
        $this->queue('runner@example.com');
        $this->clock->sleep(2 * 86400);
        $this->transport->failure = $failure;

        $this->sender->sendDue();

        self::assertSame(['pending'], $this->statuses());
        self::assertSame([1], $this->attempts());
    }

    public function testRoundEndsWhenTheServerIsUnreachable(): void
    {
        for ($i = 1; $i <= 10; ++$i) {
            $this->queue("runner$i@example.com");
        }
        $this->transport->failure = new TransportException('made to fail');

        self::assertSame(0, $this->sender->sendDue());

        self::assertCount(1, $this->transport->attempts);
    }

    /**
     * Symfony reports these two with the same exception as a refusal.
     */
    #[TestWith([0], 'closed without an answer')]
    #[TestWith([421], 'the server says it is closing')]
    public function testAClosedConnectionIsNotARefusal(int $code): void
    {
        $this->queue('runner@example.com', 'other@example.com');
        $this->transport->failure = new UnexpectedResponseException('made to fail', $code);

        self::assertSame(0, $this->sender->sendDue());

        self::assertCount(1, $this->transport->attempts);
    }

    /**
     * An email that makes the server hang up looks like a server that is down, so it ends its
     * round. The next round has to start with the others.
     */
    public function testOneThatAlwaysEndsTheRoundDelaysTheRestByOneRound(): void
    {
        $this->queue('dropped@example.com', 'runner@example.com', 'other@example.com');
        $this->transport->failures['dropped@example.com'] = new TransportException('made to fail');

        self::assertSame(0, $this->sender->sendDue());
        $this->clock->sleep(15); // So the first one is due again too.
        self::assertSame(2, $this->sender->sendDue());

        self::assertSame(['pending', 'sent', 'sent'], $this->statuses());
    }

    /**
     * Every attempt takes 16 seconds, so the first email is due again before the round ends.
     */
    public function testARoundTriesEachEmailOnceHoweverLongItTakes(): void
    {
        $this->queue('later@example.com', 'runner@example.com', 'other@example.com');
        $this->transport->failures['later@example.com'] = new UnexpectedResponseException('made to fail', 451);
        $this->transport->beforeAnswer = fn () => $this->clock->sleep(16);

        self::assertSame(2, $this->sender->sendDue());

        self::assertSame(['later@example.com', 'runner@example.com', 'other@example.com'], $this->transport->recipients());
    }

    public function testStopsBetweenEmailsWhenAsked(): void
    {
        $this->queue('runner@example.com', 'other@example.com');

        self::assertSame(1, $this->sender->sendDue(fn (): bool => 1 === \count($this->transport->attempts)));
        self::assertSame(1, $this->sender->sendDue());
    }

    /**
     * Seen from another connection while the email is being sent, so the claim is committed.
     */
    public function testNoTransactionIsOpenWhileSending(): void
    {
        $this->queue('runner@example.com');
        $other = DriverManager::getConnection($this->db->getParams());
        $seen = null;
        $this->transport->beforeAnswer = function () use ($other, &$seen): void {
            self::assertFalse($this->db->isTransactionActive());
            $seen = $other->fetchAssociative(<<<'SQL'
                SELECT
                    status,
                    attempts,
                    next_attempt_at > created_at AS put_off
                FROM outbox_emails;
                SQL);
        };

        $this->sender->sendDue();
        $other->close();

        self::assertSame(['status' => 'pending', 'attempts' => 1, 'put_off' => true], $seen);
    }

    public function testASecondWorkerClaimsAnotherEmailWithoutWaiting(): void
    {
        $this->queue('runner@example.com', 'other@example.com');
        // The other worker is a second database connection, in the middle of its claim.
        $other = DriverManager::getConnection($this->db->getParams());
        $other->beginTransaction();
        try {
            $other->executeStatement(<<<'SQL'
                UPDATE outbox_emails
                SET next_attempt_at = next_attempt_at
                WHERE id = 1;
                SQL);

            // Without SKIP LOCKED this would wait for ever, because only this process can
            // release the lock. The timeout turns that into a failure.
            $this->db->executeStatement("SET lock_timeout = '2s'");
            try {
                self::assertSame(1, $this->sender->sendDue());
            } finally {
                $this->db->executeStatement('RESET lock_timeout');
            }
        } finally {
            $other->rollBack();
            $other->close();
        }

        self::assertSame(['other@example.com'], $this->transport->recipients());
    }

    /**
     * The email went out, but that can't be saved. It is sent again rather than lost (D-8).
     */
    public function testOneThatCannotBeMarkedSentIsSentAgain(): void
    {
        $this->queue('runner@example.com', 'other@example.com');
        $db = new class($this->db->getParams(), $this->db->getDriver()) extends Connection {
            private bool $failed = false;

            public function executeStatement(string $sql, array $params = [], array $types = []): int|string
            {
                if (!$this->failed) {
                    $this->failed = true;

                    throw new \RuntimeException('made to fail');
                }

                return parent::executeStatement($sql, $params, $types);
            }
        };

        self::assertSame(1, $this->senderOn($db, $this->transport)->sendDue());
        self::assertSame(['pending', 'sent'], $this->statuses());

        $this->clock->sleep(15);
        self::assertSame(1, $this->sender->sendDue());
        self::assertSame(['runner@example.com', 'other@example.com', 'runner@example.com'], $this->transport->recipients());
    }

    /**
     * NFR-11 and NFR-12. The exceptions quote the address, as the real ones do.
     */
    public function testRecipientIsNotLogged(): void
    {
        static::getContainer()->get(RequestIdSubscriber::class)->runAs('the-request', fn () => $this->queue('runner@example.com'));
        foreach ([
            new UnexpectedResponseException('451 Try runner@example.com later', 451),
            new TransportException('Lost while sending to runner@example.com'),
            new \RuntimeException('Cannot send to runner@example.com'),
            null,
        ] as $failure) {
            $this->transport->failure = $failure;
            $this->sender->sendDue();
            $this->clock->sleep(300);
        }

        $records = $this->appLogs();
        self::assertSame(
            [
                ['Warning', 'The mail server refused an email for now'],
                ['Warning', 'Could not reach the mail server'],
                ['Error', 'Could not send an email'],
                ['Info', 'Sent an email'],
            ],
            array_map(fn (LogRecord $record): array => [$record->level->name, $record->message], $records),
        );
        self::assertSame(
            [
                ['email_id' => 1, 'attempt' => 1, 'exception_class' => UnexpectedResponseException::class, 'smtp_code' => 451],
                ['email_id' => 1, 'attempt' => 2, 'exception_class' => TransportException::class],
                ['email_id' => 1, 'attempt' => 3, 'exception_class' => \RuntimeException::class],
                ['email_id' => 1, 'attempt' => 4],
            ],
            array_column($records, 'context'),
        );
        foreach ($records as $record) {
            self::assertSame('the-request', $record->extra['request_id']);
        }
        $this->assertNothingPrivateIsLogged();
        self::assertNull(static::getContainer()->get(RequestIdSubscriber::class)->currentRequestId());
    }

    public function testARefusedEmailIsLoggedAsAnErrorOnce(): void
    {
        static::getContainer()->get(RequestIdSubscriber::class)->runAs('the-request', fn () => $this->queue('refused@example.com'));
        $this->transport->failure = new UnexpectedResponseException('550 No such user refused@example.com', 550);

        $this->sender->sendDue();
        $this->clock->sleep(3600);
        $this->sender->sendDue();

        $records = $this->appLogs();
        self::assertCount(1, $records);
        self::assertSame(['Error', 'The mail server refused an email'], [$records[0]->level->name, $records[0]->message]);
        self::assertSame(
            ['email_id' => 1, 'attempt' => 1, 'exception_class' => UnexpectedResponseException::class, 'smtp_code' => 550],
            $records[0]->context,
        );
        self::assertSame('the-request', $records[0]->extra['request_id']);
        $this->assertNothingPrivateIsLogged();
    }

    /**
     * Signup accepts this address, but Symfony's mailer doesn't, so no server ever sees it.
     */
    public function testAnAddressTheMailerRejectsIsRefusedAndLoggedOnce(): void
    {
        static::getContainer()->get(RequestIdSubscriber::class)->runAs('the-request', fn () => $this->queue('a..b@example.com'));

        $this->sender->sendDue();
        $this->clock->sleep(3600);
        $this->sender->sendDue();

        self::assertSame(['refused'], $this->statuses());
        self::assertSame([1], $this->attempts());
        self::assertSame([], $this->transport->attempts);
        $records = $this->appLogs();
        self::assertCount(1, $records);
        self::assertSame(['Error', 'The mailer rejected the address of an email'], [$records[0]->level->name, $records[0]->message]);
        self::assertSame(['email_id' => 1, 'attempt' => 1, 'exception_class' => RfcComplianceException::class], $records[0]->context);
        self::assertSame('the-request', $records[0]->extra['request_id']);
        $this->assertNothingPrivateIsLogged();
    }

    /**
     * Only that one exception means that the email can never be sent.
     */
    public function testAnUnexpectedErrorRefusesNothing(): void
    {
        $this->queue('runner@example.com');
        $this->transport->failure = new \InvalidArgumentException('made to fail');

        $this->sender->sendDue();

        self::assertSame(['pending'], $this->statuses());
    }

    /**
     * Symfony's own SMTP client, against a server that refuses two recipients.
     */
    public function testARefusalOverSmtpDoesNotEndTheRound(): void
    {
        $server = $this->startServer();
        $this->queue('runner@example.com', 'refused@example.com', 'later@example.com', 'other@example.com');

        self::assertSame(2, $this->senderOn($this->db, $this->smtp($server))->sendDue());

        self::assertSame(['sent', 'refused', 'pending', 'sent'], $this->statuses());
        self::assertSame(['accepted runner@example.com', 'accepted other@example.com'], $this->accepted($server));
        self::assertSame(1, substr_count($server->getOutput(), 'connected'), 'One connection serves the whole round.');
        self::assertSame(550, $this->appLogs()[1]->context['smtp_code']);
        $this->assertNothingPrivateIsLogged();
    }

    public function testNoConnectionOverSmtpEndsTheRound(): void
    {
        $server = $this->startServer();
        $transport = $this->smtp($server);
        $server->stop(0);
        $this->queue('runner@example.com', 'other@example.com');

        self::assertSame(0, $this->senderOn($this->db, $transport)->sendDue());

        self::assertSame([0, 0], $this->attempts());
    }

    /**
     * A refusal of the connection says nothing about the emails, whatever its code.
     */
    #[TestWith(['554'])]
    #[TestWith(['450'])]
    public function testAServerThatTurnsConnectionsAwayCostsNoAttempt(string $greeting): void
    {
        $server = $this->startServer(0, $greeting);
        $this->queue('runner@example.com', 'other@example.com');
        $this->clock->sleep(2 * 86400);

        self::assertSame(0, $this->senderOn($this->db, $this->smtp($server))->sendDue());

        self::assertSame([0, 0], $this->attempts());
        self::assertSame(['pending', 'pending'], $this->statuses());
        self::assertSame(1, substr_count($server->getOutput(), 'connected'));
        self::assertSame(['Could not reach the mail server'], array_column($this->appLogs(), 'message'));
        self::assertSame((int) $greeting, $this->appLogs()[0]->context['smtp_code']);
        $this->assertNothingPrivateIsLogged();
    }

    /**
     * Symfony reconnects by itself after a number of emails, 100 by default.
     */
    public function testBeingTurnedAwayDuringARoundCostsNoAttempt(): void
    {
        $server = $this->startServer(0, '220', '554');
        $this->queue('runner@example.com', 'other@example.com');
        $transport = $this->smtp($server);
        $transport->setRestartThreshold(1);

        self::assertSame(1, $this->senderOn($this->db, $transport)->sendDue());

        self::assertSame([1, 0], $this->attempts());
        self::assertSame(['sent', 'pending'], $this->statuses());
    }

    /**
     * Symfony's transport can test a connection before an email, and quietly make a new one. A
     * refusal of that connection would look like a refusal of the email.
     */
    public function testALostConnectionIsNotReplacedWhileSending(): void
    {
        $server = $this->startServer(0, 'drop', '554');
        $this->queue('runner@example.com');

        self::assertSame(0, $this->senderOn($this->db, $this->smtp($server))->sendDue());

        self::assertSame(['pending'], $this->statuses());
        self::assertSame(1, substr_count($server->getOutput(), 'connected'));
    }

    public function testDoesNotConnectWhenNothingIsDue(): void
    {
        $server = $this->startServer();
        $sender = $this->senderOn($this->db, $this->smtp($server));
        $this->queue('runner@example.com');
        $sender->sendDue();

        $sender->sendDue();

        self::assertSame(1, substr_count($server->getOutput(), 'connected'));
    }

    #[TestWith(['dropped@example.com'])]
    #[TestWith(['closing@example.com'])]
    public function testAConnectionLostOverSmtpEndsTheRound(string $recipient): void
    {
        $server = $this->startServer();
        $this->queue('runner@example.com', $recipient, 'other@example.com');
        $sender = $this->senderOn($this->db, $this->smtp($server));

        self::assertSame(1, $sender->sendDue());
        self::assertSame([1, 1, 0], $this->attempts());

        // The next round connects again.
        self::assertSame(1, $sender->sendDue());
        self::assertSame(['sent', 'pending', 'sent'], $this->statuses());
    }

    public function testAServerThatLeavesAfterAnEmailEndsTheRound(): void
    {
        $server = $this->startServer();
        $this->queue('last@example.com', 'runner@example.com', 'other@example.com');

        self::assertSame(1, $this->senderOn($this->db, $this->smtp($server))->sendDue());

        self::assertSame(['sent', 'pending', 'pending'], $this->statuses());
        self::assertSame([1, 1, 0], $this->attempts());
    }

    public function testASilentServerEndsTheRound(): void
    {
        $server = $this->startServer();
        $this->queue('silent@example.com', 'runner@example.com');
        $transport = $this->smtp($server);
        $transport->getStream()->setTimeout(0.5);

        $started = microtime(true);
        self::assertSame(0, $this->senderOn($this->db, $transport)->sendDue());

        self::assertLessThan(3, microtime(true) - $started);
        self::assertSame([1, 0], $this->attempts());
    }

    /**
     * A connection kept between rounds would be dead here, and cost the email its first attempt.
     */
    public function testAServerRestartBetweenRoundsCostsNoAttempt(): void
    {
        $server = $this->startServer();
        $sender = $this->senderOn($this->db, $this->smtp($server));
        $this->queue('runner@example.com');
        $sender->sendDue();
        $port = $this->port($server);
        $server->stop(0);
        $this->startServer($port);

        $this->queue('other@example.com');
        self::assertSame(1, $sender->sendDue());

        self::assertSame([1, 1], $this->attempts());
    }

    /**
     * The worker is really killed, after the server took the email and before that was saved.
     */
    public function testCrashAfterSendingSendsItAgain(): void
    {
        $server = $this->startServer();
        $this->queue('silent@example.com');
        $worker = new Process(
            ['php', 'bin/console', 'app:worker:external', '--env=test'],
            env: ['MAILER_DSN' => 'smtp://127.0.0.1:'.$this->port($server)],
        );
        $worker->start();
        $deadline = microtime(true) + 30;
        while ([] === $this->accepted($server) && $worker->isRunning() && microtime(true) < $deadline) {
            usleep(50_000);
        }
        $worker->signal(\SIGKILL);
        try {
            $worker->wait();
        } catch (ProcessSignaledException) {
            // Symfony throws this when a process was killed, which is the point here.
        }

        self::assertSame(['accepted silent@example.com'], $this->accepted($server), $worker->getErrorOutput());
        self::assertSame(['pending'], $this->statuses());

        $this->clock->sleep(60);
        self::assertSame(1, $this->sender->sendDue());
        self::assertSame(['silent@example.com'], $this->transport->recipients());
    }

    /**
     * Through Mailpit, the email catcher of the running stack.
     */
    public function testMailpitGetsTheEmailOnce(): void
    {
        $recipient = bin2hex(random_bytes(8)).'@example.com';
        $this->queue($recipient);
        $sender = $this->senderOn($this->db, MailTransportFactory::create('smtp://mail:1025'));

        self::assertSame(1, $sender->sendDue());
        $this->clock->sleep(3600);
        self::assertSame(0, $sender->sendDue());

        $mailpit = HttpClient::createForBaseUri('http://mail:8025');
        $found = $mailpit->request('GET', '/api/v1/search', ['query' => ['query' => 'to:'.$recipient]])->toArray()['messages'];
        self::assertCount(1, $found);
        // It is the developer's mailbox too, so leave nothing behind.
        $mailpit->request('DELETE', '/api/v1/messages', ['json' => ['IDs' => [$found[0]['ID']]]])->getContent();
        self::assertSame('no-reply@start-line.example', $found[0]['From']['Address']);
        self::assertSame('You are in', $found[0]['Subject']);
    }

    /**
     * Queued one second apart, so they are sent in this order.
     */
    private function queue(string ...$recipients): void
    {
        foreach ($recipients as $recipient) {
            static::getContainer()->get(Outbox::class)->queue($recipient, 'You are in', "See you there.\nBib 12");
            $this->clock->sleep(1);
        }
    }

    private function senderOn(Connection $db, TransportInterface $transport): OutboxSender
    {
        return new OutboxSender(
            $db,
            $this->clock,
            $transport,
            static::getContainer()->get(RequestIdSubscriber::class),
            static::getContainer()->get(LoggerInterface::class),
        );
    }

    /**
     * @param int    $port         0 for any free one.
     * @param string ...$greetings See smtp-server.php.
     */
    private function startServer(int $port = 0, string ...$greetings): Process
    {
        $server = new Process(['php', 'tests/Support/smtp-server.php', (string) $port, ...$greetings], timeout: null);
        $server->start();
        $this->servers[] = $server;
        $server->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'port '));

        return $server;
    }

    private function port(Process $server): int
    {
        return (int) substr($server->getOutput(), \strlen('port '));
    }

    private function smtp(Process $server): SmtpTransport
    {
        $transport = MailTransportFactory::create('smtp://127.0.0.1:'.$this->port($server));
        self::assertInstanceOf(SmtpTransport::class, $transport);

        return $transport;
    }

    /**
     * @return list<string>
     */
    private function accepted(Process $server): array
    {
        return array_values(preg_grep('/^accepted /', explode("\n", $server->getOutput())));
    }

    /**
     * The statement that docs/design.md gives for doing this by hand.
     */
    private function setBackToPending(int $id): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE outbox_emails
            SET status = 'pending',
                attempts = 0,
                next_attempt_at = now()
            WHERE id = :id
                AND status = 'refused';
            SQL, ['id' => $id]);
    }

    /**
     * @return list<string> In the order they were queued.
     */
    private function statuses(): array
    {
        return $this->db->fetchFirstColumn(<<<'SQL'
            SELECT
                status
            FROM outbox_emails
            ORDER BY id;
            SQL);
    }

    /**
     * @return list<int> In the order they were queued.
     */
    private function attempts(): array
    {
        return $this->db->fetchFirstColumn(<<<'SQL'
            SELECT
                attempts
            FROM outbox_emails
            ORDER BY id;
            SQL);
    }

    /**
     * @return list<LogRecord>
     */
    private function appLogs(): array
    {
        return array_values(array_filter(
            static::getContainer()->get('monolog.handler.test')->getRecords(),
            fn (LogRecord $record): bool => 'app' === $record->channel,
        ));
    }

    /**
     * In any channel, at any level: Symfony's mailer can log too.
     */
    private function assertNothingPrivateIsLogged(): void
    {
        $records = static::getContainer()->get('monolog.handler.test')->getRecords();
        self::assertNotEmpty($records);
        foreach ($records as $record) {
            $line = (new JsonFormatter())->format($record);
            self::assertStringNotContainsString('@example.com', $line);
            self::assertStringNotContainsString('See you there', $line);
        }
    }
}
