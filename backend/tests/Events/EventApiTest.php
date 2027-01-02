<?php

namespace App\Tests\Events;

use App\Events\EventCatalog;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;

final class EventApiTest extends DatabaseTestCase
{
    private Fixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new Fixtures($this->db);
    }

    public function testListShowsOnlyPublishedEvents(): void
    {
        $published = $this->fixtures->event([
            'name' => 'Open Run',
            'event_date' => '2027-05-01',
            'opens_at' => '2027-01-01T09:00:00-05:00',
            'closes_at' => '2027-04-01T23:59:59+00:00',
        ]);
        $this->fixtures->event(['name' => 'Secret Run', 'status' => 'draft']);
        // Times must come out in UTC even if the database session is not.
        $this->db->executeStatement("SET TIME ZONE 'Asia/Tokyo'");

        $this->client->request('GET', '/events');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([[
            'id' => $published,
            'name' => 'Open Run',
            'location' => 'Toronto',
            'eventDate' => '2027-05-01',
            'timeZone' => 'America/Toronto',
            'opensAt' => '2027-01-01T14:00:00+00:00',
            'closesAt' => '2027-04-01T23:59:59+00:00',
        ]], $this->json());
    }

    public function testDraftEventReturns404(): void
    {
        $id = $this->fixtures->event(['status' => 'draft']);

        $this->client->request('GET', '/events/'.$id);

        $this->assertNotFound();
    }

    public function testUnknownOrImpossibleEventIdReturns404(): void
    {
        foreach (['999', 'abc', '99999999999999999999', '9223372036854775808', '-1'] as $id) {
            $this->client->request('GET', '/events/'.$id);

            $this->assertNotFound();
        }
    }

    public function testEventShowsSpotsLeft(): void
    {
        $eventId = $this->fixtures->event(['description' => 'A flat course.']);
        $distanceId = $this->fixtures->distance($eventId, capacity: 10, priceCents: 4500);
        $this->db->executeStatement(<<<'SQL'
            UPDATE distances
            SET spots_taken = 4
            WHERE id = :id;
            SQL, ['id' => $distanceId]);

        $this->client->request('GET', '/events/'.$eventId);

        self::assertResponseStatusCodeSame(200);
        $event = $this->json();
        self::assertSame($eventId, $event['id']);
        self::assertSame('City Run', $event['name']);
        self::assertSame('A flat course.', $event['description']);
        self::assertSame([[
            'id' => $distanceId,
            'name' => '10K',
            'priceCents' => 4500,
            'capacity' => 10,
            'spotsLeft' => 6,
        ]], $event['distances']);
    }

    public function testEventShowsTheWaiverToAccept(): void
    {
        $default = $this->fixtures->event();
        $own = $this->fixtures->event(['waiver' => 'Trails are muddy.']);

        $this->client->request('GET', '/events/'.$default);

        self::assertSame('I take part at my own risk.', $this->json()['waiver']);

        $this->client->request('GET', '/events/'.$own);

        self::assertSame('Trails are muddy.', $this->json()['waiver']);
    }

    public function testDistanceForHoldReturnsPriceAndWindow(): void
    {
        $eventId = $this->fixtures->event([
            'opens_at' => '2027-01-01T09:00:00-05:00',
            'closes_at' => '2027-04-01T00:00:00+00:00',
        ]);
        $distanceId = $this->fixtures->distance($eventId, priceCents: 4500);

        $distance = (new EventCatalog($this->db))->distanceForHold($distanceId);

        self::assertNotNull($distance);
        self::assertSame($distanceId, $distance->id);
        self::assertSame(4500, $distance->priceCents);
        self::assertSame('2027-01-01T14:00:00+00:00', $distance->opensAt->format(\DATE_ATOM));
        self::assertSame('2027-04-01T00:00:00+00:00', $distance->closesAt->format(\DATE_ATOM));
    }

    public function testDistanceForHoldIsNullWhenMissingOrDraft(): void
    {
        $draft = $this->fixtures->distance($this->fixtures->event(['status' => 'draft']));
        $catalog = new EventCatalog($this->db);

        self::assertNull($catalog->distanceForHold($draft));
        self::assertNull($catalog->distanceForHold($draft + 1));
    }

    private function json(): mixed
    {
        return json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function assertNotFound(): void
    {
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'not_found'], $this->json());
    }
}
