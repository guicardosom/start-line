<?php

namespace App\Tests\Registration;

use App\Accounts\AccountUser;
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
        self::assertSame(['orderId', 'distanceId', 'priceCents', 'expiresAt'], array_keys($body));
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
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM hold'));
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
            'hold' => ['distanceId' => $this->distanceId, 'status' => 'active', 'expiresAt' => $hold['expiresAt']],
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

    private function signInAs(int $accountId, string $role = 'runner'): void
    {
        // Skips POST /sessions but goes through the same user provider on each request.
        $hash = $this->db->fetchOne('SELECT password_hash FROM account WHERE id = ?', [$accountId]);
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
        $this->db->executeStatement("UPDATE event SET closes_at = now() - interval '1 second' WHERE id = ?", [$this->eventId]);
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
