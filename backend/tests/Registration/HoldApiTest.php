<?php

namespace App\Tests\Registration;

use App\Accounts\AccountUser;
use App\Registration\CheckoutService;
use App\Registration\ParticipantDetails;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;

final class HoldApiTest extends DatabaseTestCase
{
    private Fixtures $fixtures;
    private int $eventId;
    private int $distanceId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new Fixtures($this->db);
        $this->eventId = $this->fixtures->event();
        $this->distanceId = $this->fixtures->distance($this->eventId, capacity: 5, priceCents: 4500);
    }

    public function testHoldingASpotReturns201ThenTheSameBodyWith200(): void
    {
        $this->signInAs($this->fixtures->account());

        $this->postHold(['distanceId' => $this->distanceId]);

        self::assertResponseStatusCodeSame(201);
        $body = $this->json();
        self::assertSame(['holdId', 'orderId', 'distanceId', 'priceCents', 'expiresAt'], array_keys($body));
        self::assertSame($this->db->fetchOne(<<<'SQL'
            SELECT
                id
            FROM holds;
            SQL), $body['holdId']);
        self::assertSame($this->distanceId, $body['distanceId']);
        self::assertSame(4500, $body['priceCents']);
        self::assertStringEndsWith('+00:00', $body['expiresAt']);
        self::assertEqualsWithDelta(time() + 600, (new \DateTimeImmutable($body['expiresAt']))->getTimestamp(), 5);

        $this->postHold(['distanceId' => $this->distanceId]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($body, $this->json());
    }

    public function testRepeatingAfterRegistrationClosesReturns200(): void
    {
        $this->signInAs($this->fixtures->account());
        $this->postHold(['distanceId' => $this->distanceId]);
        $body = $this->json();
        $this->closeRegistration();

        $this->postHold(['distanceId' => $this->distanceId]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($body, $this->json());
    }

    public function testRefusalsReturn409WithTheReason(): void
    {
        $full = $this->fixtures->distance($this->eventId, capacity: 0);
        $other = $this->fixtures->distance($this->eventId);
        $this->signInAs($this->fixtures->account());

        $this->postHold(['distanceId' => $full]);
        $this->assertError(409, 'sold_out');

        $this->postHold(['distanceId' => $this->distanceId]);
        $this->postHold(['distanceId' => $other]);
        $this->assertError(409, 'hold_exists');

        $this->closeRegistration();
        $this->postHold(['distanceId' => $other]);
        $this->assertError(409, 'registration_closed');
    }

    public function testUnknownDistanceReturns404(): void
    {
        $this->signInAs($this->fixtures->account());

        $this->postHold(['distanceId' => 999]);

        $this->assertError(404, 'not_found');
    }

    public function testDistanceIdMustBeAnInteger(): void
    {
        $this->signInAs($this->fixtures->account());

        $bodies = ['{}', '{"distanceId":"1"}', '{"distanceId":1.5}', '{"distanceId":null}', '{"distanceId":99999999999999999999}', 'not json', '5', ''];
        foreach ($bodies as $body) {
            $this->client->request('POST', '/holds', server: ['CONTENT_TYPE' => 'application/json'], content: $body);

            $this->assertError(422, 'invalid_request');
        }

        // Right body, wrong content type: a plain HTML form on another site can send this.
        $this->client->request('POST', '/holds', server: ['CONTENT_TYPE' => 'text/plain'], content: '{"distanceId":'.$this->distanceId.'}');
        $this->assertError(422, 'invalid_request');
        self::assertSame(0, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM holds;
            SQL));
    }

    public function testSigningInIsRequired(): void
    {
        $this->postHold(['distanceId' => $this->distanceId]);
        $this->assertError(401, 'not_signed_in');

        $this->client->request('GET', '/orders/1');
        $this->assertError(401, 'not_signed_in');
    }

    public function testOrganizersAreForbidden(): void
    {
        $this->signInAs($this->fixtures->account('org@example.com', 'organizer'), 'organizer');

        $this->postHold(['distanceId' => $this->distanceId]);
        $this->assertError(403, 'forbidden');

        $this->client->request('GET', '/orders/1');
        $this->assertError(403, 'forbidden');
    }

    public function testOwnerSeesTheirOrder(): void
    {
        $this->signInAs($this->fixtures->account());
        $this->postHold(['distanceId' => $this->distanceId]);
        $hold = $this->json();

        $this->client->request('GET', '/orders/'.$hold['orderId']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            'id' => $hold['orderId'],
            'status' => 'open',
            'priceCents' => 4500,
            'hold' => ['holdId' => $hold['holdId'], 'distanceId' => $this->distanceId, 'status' => 'active', 'expiresAt' => $hold['expiresAt']],
        ], $this->json());
    }

    public function testAnotherRunnersOrderIsNotFound(): void
    {
        $this->signInAs($this->fixtures->account('owner@example.com'));
        $this->postHold(['distanceId' => $this->distanceId]);
        $orderId = $this->json()['orderId'];
        $this->signInAs($this->fixtures->account('other@example.com'));

        foreach ([$orderId, $orderId + 1, '99999999999999999999'] as $id) {
            $this->client->request('GET', '/orders/'.$id);

            $this->assertError(404, 'not_found');
        }
    }

    public function testReleasingReturnsTheSpotAtOnce(): void
    {
        $this->signInAs($this->fixtures->account());
        $hold = $this->holdASpot();

        $this->release($hold['holdId']);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $this->client->getResponse()->getContent());
        $this->assertSpotsTaken(0);
        $this->client->request('GET', '/orders/'.$hold['orderId']);
        self::assertSame('released', $this->json()['status']);
        self::assertSame('released', $this->json()['hold']['status']);
    }

    public function testReleasingTwiceReturnsTheSpotOnce(): void
    {
        $this->signInAs($this->fixtures->account('first@example.com'));
        $this->holdASpot();
        $this->signInAs($this->fixtures->account('second@example.com'));
        $holdId = $this->holdASpot()['holdId'];
        $this->release($holdId);

        $this->release($holdId);

        $this->assertError(409, 'hold_not_active');
        $this->assertSpotsTaken(1);
    }

    public function testAnotherRunnersHoldIsNotFoundAndUntouched(): void
    {
        $this->signInAs($this->fixtures->account('owner@example.com'));
        $holdId = $this->holdASpot()['holdId'];
        $this->signInAs($this->fixtures->account('other@example.com'));

        // Overdue or not, someone else's hold is left alone.
        foreach (['10 minutes', '-1 second'] as $expiresIn) {
            $this->expireIn($expiresIn);

            $this->release($holdId);

            $this->assertError(404, 'not_found');
            self::assertSame('active', $this->db->fetchOne(<<<'SQL'
                SELECT
                    status
                FROM holds;
                SQL));
            $this->assertSpotsTaken(1);
        }
    }

    public function testMissingOrMalformedHoldIdIsNotFound(): void
    {
        $this->signInAs($this->fixtures->account());

        foreach (['999', '0', '-1', 'abc', '99999999999999999999'] as $id) {
            $this->release($id);

            $this->assertError(404, 'not_found');
        }
    }

    public function testAnotherDistanceCanBeHeldAfterReleasing(): void
    {
        $other = $this->fixtures->distance($this->eventId);
        $this->signInAs($this->fixtures->account());
        $this->release($this->holdASpot()['holdId']);

        $this->postHold(['distanceId' => $other]);

        self::assertResponseStatusCodeSame(201);
        $this->assertSpotsTaken(0);
        $this->assertSpotsTaken(1, $other);
    }

    public function testUsedAndExpiredHoldsCannotBeReleased(): void
    {
        $this->signInAs($this->fixtures->account());
        $holdId = $this->holdASpot()['holdId'];

        foreach (['used', 'expired'] as $status) {
            $this->db->executeStatement(<<<'SQL'
                UPDATE holds
                SET status = :status;
                SQL, ['status' => $status]);

            $this->release($holdId);

            $this->assertError(409, 'hold_not_active');
            // The status was forced by hand, so the spot is still counted.
            $this->assertSpotsTaken(1);
        }
    }

    public function testOverdueHoldIsExpiredInsteadOfReleased(): void
    {
        $this->signInAs($this->fixtures->account());
        $hold = $this->holdASpot();
        $this->expireIn('-1 second');

        $this->release($hold['holdId']);

        $this->assertError(409, 'hold_not_active');
        self::assertSame('expired', $this->db->fetchOne(<<<'SQL'
            SELECT
                status
            FROM holds;
            SQL));
        self::assertSame('expired', $this->db->fetchOne(<<<'SQL'
            SELECT
                status
            FROM orders;
            SQL));
        $this->assertSpotsTaken(0);
    }

    public function testHoldWithAPendingPaymentCannotBeReleased(): void
    {
        $accountId = $this->fixtures->account();
        $this->signInAs($accountId);
        $hold = $this->holdASpot();
        $participant = ParticipantDetails::fromArray([
            'participant' => [
                'name' => 'Ana Lima',
                'birthDate' => '1990-05-17',
                'emergencyContact' => ['name' => 'Rui Lima', 'phone' => '555-0100'],
            ],
            'waiverAccepted' => true,
        ]);
        static::getContainer()->get(CheckoutService::class)->start($accountId, $hold['orderId'], $participant, 'key-1');

        $this->release($hold['holdId']);

        $this->assertError(409, 'payment_pending');
        $this->assertSpotsTaken(1);
    }

    public function testReleasingNeedsASignedInRunner(): void
    {
        $this->release(1);
        $this->assertError(401, 'not_signed_in');

        $this->signInAs($this->fixtures->account('org@example.com', 'organizer'), 'organizer');
        $this->release(1);
        $this->assertError(403, 'forbidden');
    }

    /**
     * @return array<string, mixed> the response body
     */
    private function holdASpot(): array
    {
        $this->postHold(['distanceId' => $this->distanceId]);
        self::assertResponseStatusCodeSame(201);

        return $this->json();
    }

    private function release(int|string $holdId): void
    {
        $this->client->request('DELETE', '/holds/'.$holdId);
    }

    private function expireIn(string $interval): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE holds
            SET expires_at = now() + CAST(:interval AS interval);
            SQL, ['interval' => $interval]);
    }

    private function assertSpotsTaken(int $expected, ?int $distanceId = null): void
    {
        self::assertSame($expected, $this->db->fetchOne(<<<'SQL'
            SELECT
                spots_taken
            FROM distances
            WHERE id = :id;
            SQL, ['id' => $distanceId ?? $this->distanceId]));
    }

    private function signInAs(int $accountId, string $role = 'runner'): void
    {
        // Skips POST /sessions but goes through the same user provider on each request.
        $hash = $this->db->fetchOne(<<<'SQL'
            SELECT
                password_hash
            FROM accounts
            WHERE id = :id;
            SQL, ['id' => $accountId]);
        $this->client->loginUser(new AccountUser($accountId, $hash, $role));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function postHold(array $body): void
    {
        $this->client->jsonRequest('POST', '/holds', $body);
    }

    private function closeRegistration(): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE events
            SET closes_at = now() - interval '1 second'
            WHERE id = :id;
            SQL, ['id' => $this->eventId]);
    }

    private function assertError(int $status, string $code): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertSame(['error' => $code], $this->json());
    }

    private function json(): mixed
    {
        return json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
