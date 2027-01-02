<?php

namespace App\Tests\Registration;

use App\Payments\PaymentProvider;
use App\Registration\CheckoutService;
use App\Registration\HoldService;
use App\Registration\ParticipantDetails;
use App\Registration\PayOutcome;
use App\Tests\Support\ApiRequests;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;

final class RegistrationApiTest extends DatabaseTestCase
{
    use ApiRequests;

    private Fixtures $fixtures;
    private int $accountId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new Fixtures($this->db);
        $this->accountId = $this->fixtures->account();
    }

    public function testListsTheRunnersRegistrationsNewestFirst(): void
    {
        $first = $this->fixtures->distance($this->fixtures->event(['name' => 'City Run', 'event_date' => '2027-05-01']));
        $second = $this->fixtures->distance($this->fixtures->event(['name' => 'Trail Run', 'event_date' => '2027-04-01']));
        $firstOrder = $this->register($this->accountId, $first, 'Ana Lima', PayOutcome::Confirmed);
        $secondOrder = $this->register($this->accountId, $second, 'Bo Diaz', PayOutcome::Pending);
        $this->signInAs($this->accountId);

        $this->client->request('GET', '/registrations');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            [
                'id' => 2,
                'orderId' => $secondOrder,
                'status' => 'pending',
                'participantName' => 'Bo Diaz',
                'eventName' => 'Trail Run',
                'distanceName' => '10K',
                'eventDate' => '2027-04-01',
            ],
            [
                'id' => 1,
                'orderId' => $firstOrder,
                'status' => 'confirmed',
                'participantName' => 'Ana Lima',
                'eventName' => 'City Run',
                'distanceName' => '10K',
                'eventDate' => '2027-05-01',
            ],
        ], $this->json());
    }

    public function testAnotherRunnersRegistrationsNeverAppear(): void
    {
        $distanceId = $this->fixtures->distance($this->fixtures->event());
        $this->register($this->accountId, $distanceId, 'Ana Lima', PayOutcome::Confirmed);
        $this->signInAs($this->fixtures->account('other@example.com'));

        $this->client->request('GET', '/registrations');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->json());
    }

    public function testNeedsASignedInRunner(): void
    {
        $this->client->request('GET', '/registrations');
        $this->assertError(401, 'not_signed_in');

        $this->signInAs($this->fixtures->account('org@example.com', 'organizer'), 'organizer');
        $this->client->request('GET', '/registrations');
        $this->assertError(403, 'forbidden');
    }

    /**
     * @return int The order's ID.
     */
    private function register(int $accountId, int $distanceId, string $name, PayOutcome $expected): int
    {
        static::getContainer()->get(PaymentProvider::class)->losesAnswer = PayOutcome::Pending === $expected;
        $orderId = static::getContainer()->get(HoldService::class)->startHold($accountId, $distanceId)->hold->orderId;
        $participant = ParticipantDetails::fromArray(Fixtures::paymentBody($name));

        $result = static::getContainer()->get(CheckoutService::class)->pay($accountId, $orderId, $participant, "key-of-order-{$orderId}", 'tok_ok');

        self::assertSame($expected, $result->outcome);

        return $orderId;
    }
}
