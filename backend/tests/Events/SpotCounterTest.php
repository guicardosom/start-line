<?php

namespace App\Tests\Events;

use App\Events\SpotCounter;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;

final class SpotCounterTest extends DatabaseTestCase
{
    private Fixtures $fixtures;
    private SpotCounter $counter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = new Fixtures($this->db);
        // Built by hand: the test container drops services that no app code uses yet.
        $this->counter = new SpotCounter($this->db);
    }

    public function testTakesSpotsUntilCapacity(): void
    {
        $id = $this->fixtures->distance($this->fixtures->event(), capacity: 2);
        self::assertTrue($this->counter->takeSpot($id));
        self::assertTrue($this->counter->takeSpot($id));
        self::assertFalse($this->counter->takeSpot($id));
        self::assertSame(2, $this->counter->allTaken()[$id]);
    }

    public function testReleasedSpotCanBeTakenAgain(): void
    {
        $id = $this->fixtures->distance($this->fixtures->event(), capacity: 1);
        self::assertTrue($this->counter->takeSpot($id));

        $this->counter->releaseSpot($id);

        self::assertSame(0, $this->counter->allTaken()[$id]);
        self::assertTrue($this->counter->takeSpot($id));
    }

    public function testReleasingBelowZeroThrows(): void
    {
        $id = $this->fixtures->distance($this->fixtures->event());

        $this->expectException(\LogicException::class);
        $this->counter->releaseSpot($id);
    }
}
