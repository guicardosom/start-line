<?php

namespace App\Tests\Registration;

use App\Payments\PaymentProvider;
use App\Payments\PaymentStore;
use App\Payments\ProviderResult;
use App\Payments\RefundService;
use App\Registration\CheckoutService;
use App\Registration\HoldExpirer;
use App\Registration\HoldService;
use App\Registration\OrderReader;
use App\Registration\ParticipantDetails;
use App\Registration\PayOutcome;
use App\Registration\RegistrationFinisher;
use App\Shared\RequestIdSubscriber;
use App\Tests\Support\ApiRequests;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\FakePaymentProvider;
use App\Tests\Support\Fixtures;
use Doctrine\DBAL\Connection;
use Monolog\Formatter\JsonFormatter;
use Monolog\Level;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;

final class PaymentApiTest extends DatabaseTestCase
{
    use ApiRequests;

    private const KEY = 'first-request-key-0001';
    private const OTHER_KEY = 'other-request-key-0002';
    private const PRICE_CENTS = 4500;

    private Fixtures $fixtures;
    private FakePaymentProvider $provider;
    private int $distanceId;
    private int $accountId;
    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();

        // The client would otherwise build a new container for its second request, with a new
        // fake provider that has seen no charges.
        $this->client->disableReboot();
        $this->provider = static::getContainer()->get(PaymentProvider::class);
        $this->fixtures = new Fixtures($this->db);
        $this->distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 2, priceCents: self::PRICE_CENTS);
        $this->accountId = $this->fixtures->account();
        $this->orderId = $this->holdASpot($this->accountId);
        $this->signInAs($this->accountId);
    }

    public function testPayingConfirmsTheRegistrationOnce(): void
    {
        $this->pay();

        self::assertResponseStatusCodeSame(200);
        $body = $this->json();
        self::assertSame(['status' => 'confirmed', 'registrationId' => $this->registrationId('confirmed')], $body);

        // The same key, and a new one from a second tab.
        foreach ([self::KEY, self::OTHER_KEY] as $key) {
            $this->pay($key);

            self::assertResponseStatusCodeSame(200);
            self::assertSame($body, $this->json());
        }
        self::assertSame([['key' => self::KEY, 'amountCents' => self::PRICE_CENTS, 'token' => 'tok_ok']], $this->provider->charges);
    }

    #[TestWith([ProviderResult::Declined])]
    #[TestWith([ProviderResult::NeverCharged])]
    public function testFailedPaymentCanBeRetriedWithANewKey(ProviderResult $result): void
    {
        $this->provider->result = $result;
        $this->pay();
        $this->assertError(402, 'payment_failed');

        $this->provider->result = ProviderResult::Charged;
        $this->pay();
        $this->assertError(402, 'payment_failed');
        self::assertCount(1, $this->provider->charges);

        $this->pay(self::OTHER_KEY);
        self::assertResponseStatusCodeSame(200);
    }

    public function testLostAnswerIsPendingNotFailed(): void
    {
        $this->provider->losesAnswer = true;

        $this->pay();

        $this->assertPending();
        self::assertSame(ProviderResult::Charged, $this->provider->results[self::KEY]);
        self::assertSame('pending', $this->value('payments', 'status'));
        self::assertSame('active', $this->value('holds', 'status'));
    }

    public function testRepeatWhilePendingDoesNotCallTheProvider(): void
    {
        $this->provider->losesAnswer = true;
        $this->pay();

        foreach ([self::KEY, self::OTHER_KEY] as $key) {
            $this->pay($key);

            $this->assertPending();
        }
        self::assertCount(1, $this->provider->charges);
    }

    public function testChargeWhoseResultCannotBeSavedIsPending(): void
    {
        // finish() marks the payment paid, then throws because there is nothing to confirm.
        $this->provider->duringCharge = function (): void {
            $this->db->executeStatement(<<<'SQL'
                DELETE FROM registrations;
                SQL);
        };

        $this->pay();

        $this->assertPending();
        $logged = $this->whatTheAppWouldLog();
        self::assertMatchesRegularExpression('/"message":"Could not save the result of a payment","context":\{"payment_id":1,.*"level_name":"ERROR"/', $logged);
        self::assertStringNotContainsString(self::KEY, $logged);
        self::assertStringNotContainsString('tok_ok', $logged);
        // An open transaction would stay on the reused connection (D-18), and would show the
        // payment as paid here.
        self::assertFalse($this->db->isTransactionActive());
        self::assertFalse($this->db->getNativeConnection()->inTransaction());
        self::assertSame('pending', $this->value('payments', 'status'));

        $this->pay();

        $this->assertPending();
        self::assertCount(1, $this->provider->charges);
    }

    public function testSavedResultThatCannotBeReadIsPending(): void
    {
        // Fails the query for the result, once the payment has been finished.
        $db = new class($this->db->getParams(), $this->db->getDriver()) extends Connection {
            public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
            {
                return str_contains($query, 'AS registration_id')
                    ? throw new \RuntimeException('The connection was lost.')
                    : parent::fetchAssociative($query, $params, $types);
            }
        };
        $container = static::getContainer();
        $checkout = new CheckoutService(
            $db,
            new PaymentStore($db, new NativeClock(), new RequestIdSubscriber()),
            $container->get(HoldExpirer::class),
            new NativeClock(),
            $this->provider,
            $container->get(RegistrationFinisher::class),
            new NullLogger(),
        );

        $result = $checkout->pay($this->accountId, $this->orderId, ParticipantDetails::fromArray(Fixtures::paymentBody()), self::KEY, 'tok_ok');

        self::assertSame(PayOutcome::Pending, $result->outcome);
        self::assertSame('paid', $this->value('payments', 'status'));

        // A repeat reads the result again.
        $this->pay();
        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, $this->provider->charges);
    }

    public function testFreeRaceGoesThroughTheSameSteps(): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE orders
            SET price_cents = 0;
            SQL);

        $this->pay();

        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $this->value('payments', 'amount_cents'));
        self::assertSame('paid', $this->value('payments', 'status'));
        self::assertSame([0], array_column($this->provider->charges, 'amountCents'));
    }

    public function testNoTransactionIsOpenDuringTheCharge(): void
    {
        $open = [];
        $this->provider->duringCharge = function () use (&$open): void {
            $open[] = $this->db->isTransactionActive();
        };

        $this->pay();

        self::assertResponseStatusCodeSame(200);
        self::assertSame([false], $open);
    }

    public function testRepeatingARefundedPaymentSaysRefunded(): void
    {
        $this->loseTheSpotDuringTheCharge();

        $this->pay();
        $this->assertError(409, 'refunded');

        foreach ([self::KEY, self::OTHER_KEY] as $key) {
            $this->pay($key);

            $this->assertError(409, 'refunded');
        }
        self::assertSame('paid', $this->value('payments', 'status'));
        self::assertCount(1, $this->provider->charges);
    }

    public function testEndedHoldIsRefused(): void
    {
        $this->makeOverdue('1 second');

        $this->pay();

        $this->assertNotCharged(409, 'hold_not_active');
    }

    public function testRegisteredParticipantIsRefused(): void
    {
        $this->pay();
        $this->provider->charges = [];
        $this->switchToAnotherRunner();

        $this->pay(self::OTHER_KEY);

        $this->assertNotCharged(409, 'already_registered');
    }

    public function testParticipantBeingPaidForElsewhereIsRefused(): void
    {
        $this->provider->losesAnswer = true;
        $this->pay();
        $this->provider->charges = [];
        $this->switchToAnotherRunner();

        $this->pay(self::OTHER_KEY);

        $this->assertNotCharged(409, 'registration_in_progress');
    }

    public function testKeyOfAnotherOrderIsRefused(): void
    {
        $this->pay();
        $this->provider->charges = [];
        $this->switchToAnotherRunner();

        $this->pay(self::KEY, Fixtures::paymentBody('Bo Diaz'));

        $this->assertNotCharged(409, 'key_reused');
    }

    public function testInvalidKeyIsRefused(): void
    {
        foreach ([null, '', str_repeat('a', 15), str_repeat('a', 65), 'sixteen chars ok', 'sixteen_chars_ok', "first-request-key\n", 'clé-clé-clé-clé-clé'] as $key) {
            $this->pay($key);

            $this->assertNotCharged(422, 'invalid_request');
        }
    }

    #[TestWith([16])]
    #[TestWith([64])]
    public function testShortestAndLongestKeysAreAccepted(int $length): void
    {
        $this->pay(str_repeat('a', $length));

        self::assertResponseStatusCodeSame(200);
    }

    public function testInvalidBodyIsRefused(): void
    {
        $valid = Fixtures::paymentBody();
        $bodies = [
            '', 'not json', '5', 'null', '[]',
            json_encode(['paymentToken' => null] + $valid),
            json_encode(['paymentToken' => ''] + $valid),
            json_encode(['paymentToken' => 5] + $valid),
            json_encode(['paymentToken' => ['tok_ok']] + $valid),
            json_encode(array_diff_key($valid, ['paymentToken' => true])),
            json_encode(array_diff_key($valid, ['participant' => true])),
            json_encode(['participant' => 'Ana Lima'] + $valid),
            json_encode(['waiverAccepted' => false] + $valid),
        ];
        foreach ($bodies as $body) {
            $this->client->request('POST', $this->path(), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => self::KEY], content: $body);

            $this->assertNotCharged(422, 'invalid_request');
        }

        // Right body, wrong content type: a plain HTML form on another site can send this.
        $this->client->request('POST', $this->path(), server: ['CONTENT_TYPE' => 'text/plain', 'HTTP_IDEMPOTENCY_KEY' => self::KEY], content: json_encode($valid));
        $this->assertNotCharged(422, 'invalid_request');
    }

    public function testAnotherRunnersOrderIsNotFound(): void
    {
        $this->signInAs($this->fixtures->account('other@example.com'));

        foreach ([$this->orderId, 999, '99999999999999999999'] as $orderId) {
            $this->orderId = (int) $orderId;
            $this->client->jsonRequest('POST', "/orders/{$orderId}/payments", Fixtures::paymentBody(), ['HTTP_IDEMPOTENCY_KEY' => self::KEY]);

            $this->assertNotCharged(404, 'not_found');
        }
    }

    /**
     * A saved payment is answered before most checks, so it must not be reached by someone else.
     */
    public function testAnotherRunnersPaidOrderIsNotFound(): void
    {
        $this->pay();
        self::assertResponseStatusCodeSame(200);
        $this->provider->charges = [];
        $before = $this->everythingAboutPayments();
        $this->signInAs($this->fixtures->account('other@example.com'));

        foreach ([self::KEY, self::OTHER_KEY] as $key) {
            $this->pay($key, Fixtures::paymentBody('Bo Diaz'));

            $this->assertError(404, 'not_found');
        }
        self::assertSame([], $this->provider->charges);
        self::assertSame($before, $this->everythingAboutPayments());
    }

    public function testSigningInIsRequired(): void
    {
        $this->client->getCookieJar()->clear();

        $this->pay();

        $this->assertNotCharged(401, 'not_signed_in');
    }

    public function testOrganizersAreForbidden(): void
    {
        $this->signInAs($this->fixtures->account('org@example.com', 'organizer'), 'organizer');

        $this->pay();

        $this->assertNotCharged(403, 'forbidden');
    }

    public function testNothingPersonalIsLogged(): void
    {
        $logged = '';
        foreach ([false, true] as $losesAnswer) {
            $this->provider->losesAnswer = $losesAnswer;
            $this->pay($losesAnswer ? self::OTHER_KEY : self::KEY, Fixtures::paymentBody($losesAnswer ? 'Bo Diaz' : 'Ana Lima'));
            $logged .= $this->whatTheAppWouldLog();
            $this->pay('too-short');
            $logged .= $this->whatTheAppWouldLog();
            $this->switchToAnotherRunner();
        }

        // Proof that it looked at the line about the lost answer.
        self::assertStringContainsString('"payment_id":2', $logged);
        foreach (['Ana', 'Bo Diaz', 'Rui', 'Lima', '1990-05-17', '555-0100', 'tok_ok', self::KEY, self::OTHER_KEY, 'too-short', '@example.com'] as $private) {
            self::assertStringNotContainsStringIgnoringCase($private, $logged);
        }
    }

    public function testOrderShowsAPendingThenAPaidPayment(): void
    {
        $this->provider->losesAnswer = true;
        $this->pay();
        $this->provider->charges = [];

        $this->assertOrderShows(['status' => 'open', 'payment' => ['status' => 'pending'], 'refund' => null, 'registrationId' => null]);

        $payment = static::getContainer()->get(PaymentStore::class)->findByRequestKey(self::KEY);
        static::getContainer()->get(RegistrationFinisher::class)->finish($payment, ProviderResult::Charged);

        $this->assertOrderShows(['status' => 'completed', 'payment' => ['status' => 'paid'], 'refund' => null, 'registrationId' => $this->registrationId('confirmed')]);
        self::assertSame([[], []], [$this->provider->charges, $this->provider->closes]);
    }

    public function testOrderShowsTheLatestPayment(): void
    {
        $this->provider->result = ProviderResult::Declined;
        $this->pay();
        $this->assertOrderShows(['status' => 'open', 'payment' => ['status' => 'failed'], 'refund' => null, 'registrationId' => null]);

        $this->provider->losesAnswer = true;
        $this->pay(self::OTHER_KEY);
        $this->assertOrderShows(['status' => 'open', 'payment' => ['status' => 'pending'], 'refund' => null, 'registrationId' => null]);
    }

    public function testOrderShowsARefund(): void
    {
        $this->loseTheSpotDuringTheCharge();
        $this->pay();

        $this->assertOrderShows(['status' => 'refunded', 'payment' => ['status' => 'paid'], 'refund' => ['status' => 'pending'], 'registrationId' => null]);
    }

    public function testOrderShowsARefusedRefund(): void
    {
        $this->loseTheSpotDuringTheCharge();
        $this->pay();
        $this->provider->refusedChargeKeys = [self::KEY];
        static::getContainer()->get(RefundService::class)->sendDue();

        $this->assertOrderShows(['status' => 'refunded', 'payment' => ['status' => 'paid'], 'refund' => ['status' => 'refused'], 'registrationId' => null]);
    }

    public function testOrderIsNotMixedUpByAPaymentFinishedWhileItIsRead(): void
    {
        $this->provider->losesAnswer = true;
        $this->pay();
        $payment = static::getContainer()->get(PaymentStore::class)->findByRequestKey(self::KEY);
        // Finishes the payment, on the test's connection, after the reader has read the order
        // and just before it reads the payment.
        $db = new class($this->db->getParams(), $this->db->getDriver()) extends Connection {
            public ?\Closure $beforeReadingPayments = null;

            public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
            {
                if (str_contains($query, 'FROM payments')) {
                    ($this->beforeReadingPayments)();
                }

                return parent::fetchAssociative($query, $params, $types);
            }
        };
        $finished = 0;
        $db->beforeReadingPayments = function () use ($payment, &$finished): void {
            static::getContainer()->get(RegistrationFinisher::class)->finish($payment, ProviderResult::Charged);
            ++$finished;
        };
        $clock = new NativeClock();
        $requestIds = new RequestIdSubscriber();
        $reader = new OrderReader(
            $db,
            new PaymentStore($db, $clock, $requestIds),
            new RefundService($db, $clock, $this->provider, $requestIds, new NullLogger()),
        );

        $order = $reader->findForAccount($this->orderId, $this->accountId);

        self::assertSame(1, $finished, 'the payment was not finished during the read');
        self::assertSame(['open', ['status' => 'pending'], null], [$order['status'], $order['payment'], $order['registrationId']]);
    }

    private function path(): string
    {
        return "/orders/{$this->orderId}/payments";
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function pay(?string $key = self::KEY, ?array $body = null): void
    {
        $this->client->jsonRequest('POST', $this->path(), $body ?? Fixtures::paymentBody(), null === $key ? [] : ['HTTP_IDEMPOTENCY_KEY' => $key]);
    }

    /**
     * @return int The order's ID.
     */
    private function holdASpot(int $accountId): int
    {
        return static::getContainer()->get(HoldService::class)->startHold($accountId, $this->distanceId)->hold->orderId;
    }

    private function switchToAnotherRunner(): void
    {
        $accountId = $this->fixtures->account(bin2hex(random_bytes(4)).'@example.com');
        // Room for every runner a test needs.
        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET capacity = 10;
            SQL);
        $this->orderId = $this->holdASpot($accountId);
        $this->signInAs($accountId);
    }

    /**
     * While the provider is charging, the hold ends and others take every spot.
     */
    private function loseTheSpotDuringTheCharge(): void
    {
        $this->provider->duringCharge = function (): void {
            $this->makeOverdue('3 minutes');
            static::getContainer()->get(HoldExpirer::class)->expireOverdue();
            foreach (['b@example.com', 'c@example.com'] as $email) {
                $this->holdASpot($this->fixtures->account($email));
            }
        };
    }

    private function makeOverdue(string $by): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE holds
            SET expires_at = now() - CAST(:by AS interval);
            SQL, ['by' => $by]);
    }

    private function assertPending(): void
    {
        self::assertResponseStatusCodeSame(202);
        self::assertSame(['status' => 'pending'], $this->json());
    }

    private function assertNotCharged(int $status, string $code): void
    {
        $this->assertError($status, $code);
        self::assertSame([], $this->provider->charges);
        self::assertSame(0, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM payments
            WHERE order_id = :order_id;
            SQL, ['order_id' => $this->orderId]));
    }

    /**
     * @param array<string, mixed> $expected
     */
    private function assertOrderShows(array $expected): void
    {
        $this->client->request('GET', '/orders/'.$this->orderId);

        self::assertResponseStatusCodeSame(200);
        $order = $this->json();
        self::assertSame(['id', 'status', 'priceCents', 'hold', 'payment', 'refund', 'registrationId'], array_keys($order));
        self::assertSame($expected, array_intersect_key($order, $expected));
    }

    private function registrationId(string $status): int
    {
        return $this->db->fetchOne(<<<'SQL'
            SELECT
                id
            FROM registrations
            WHERE order_id = :order_id
                AND status = :status;
            SQL, ['order_id' => $this->orderId, 'status' => $status]);
    }

    /**
     * @return array<string, list<array<string, mixed>>> Table => its rows.
     */
    private function everythingAboutPayments(): array
    {
        $rows = [];
        foreach (['orders', 'holds', 'distances', 'participants', 'registrations', 'payments', 'refunds', 'outbox_emails'] as $table) {
            $rows[$table] = $this->db->fetchAllAssociative(sprintf('SELECT * FROM %s ORDER BY id', $this->db->quoteSingleIdentifier($table)));
        }

        return $rows;
    }

    /**
     * For a table with a single row.
     */
    private function value(string $table, string $column): mixed
    {
        return $this->db->fetchOne(sprintf(
            'SELECT %s FROM %s',
            $this->db->quoteSingleIdentifier($column),
            $this->db->quoteSingleIdentifier($table),
        ));
    }

    /**
     * The records of the last request that config/packages/monolog.yaml would let through
     * outside tests. In tests everything is recorded, including each query's parameters.
     */
    private function whatTheAppWouldLog(): string
    {
        $formatter = new JsonFormatter();
        $logged = '';
        foreach (static::getContainer()->get('monolog.handler.test')->getRecords() as $record) {
            $isFramework = \in_array($record->channel, ['event', 'request', 'security', 'doctrine', 'console', 'http_client'], true);
            if (($isFramework ? Level::Warning : Level::Info)->includes($record->level)) {
                $logged .= $formatter->format($record);
            }
        }

        return $logged;
    }
}
