<?php

namespace App\Tests\Registration;

use App\Registration\ParticipantDetails;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParticipantDetailsTest extends TestCase
{
    public function testKeepsWhatWasSentWithoutSurroundingSpaces(): void
    {
        $details = ParticipantDetails::fromArray($this->body([
            'name' => "  Ana Lima\u{00A0}",
            'contactName' => ' Rui Lima ',
            'contactPhone' => ' 555-0100 ',
        ]));

        self::assertSame('Ana Lima', $details->name);
        self::assertSame('1990-05-17', $details->birthDate);
        self::assertSame('Rui Lima', $details->emergencyContactName);
        self::assertSame('555-0100', $details->emergencyContactPhone);
    }

    public function testAcceptsTheLimits(): void
    {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
        // Two bytes each, so this also checks that characters are counted, not bytes.
        $longest = str_repeat('é', 200);

        foreach ([
            ['name' => 'A'],
            ['name' => $longest],
            ['name' => " {$longest} "],
            ['birthDate' => '1900-01-01'],
            ['birthDate' => '2024-02-29'],
            ['birthDate' => $today],
            ['contactName' => 'R'],
            ['contactName' => $longest],
            ['contactPhone' => '911'],
            ['contactPhone' => str_repeat('1', 30)],
        ] as $changes) {
            self::assertNotNull(ParticipantDetails::fromArray($this->body($changes)), json_encode($changes));
        }
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('invalidValues')]
    public function testRefusesInvalidValues(array $changes): void
    {
        self::assertNull(ParticipantDetails::fromArray($this->body($changes)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidValues(): iterable
    {
        foreach (['name' => 200, 'contactName' => 200, 'contactPhone' => 30] as $field => $longest) {
            yield "$field missing" => [[$field => null]];
            yield "$field not a string" => [[$field => 12345]];
            yield "$field an array" => [[$field => ['Ana']]];
            yield "$field empty" => [[$field => '']];
            yield "$field only spaces" => [[$field => " \u{00A0}\u{3000}  "]];
            yield "$field too long" => [[$field => str_repeat('1', $longest + 1)]];
            yield "$field with a NUL" => [[$field => "123\u{0000}456"]];
            yield "$field ending in a line break" => [[$field => "12345\n"]];
            yield "$field with a control character above ASCII" => [[$field => "123\u{0085}456"]];
            yield "$field not UTF-8" => [[$field => "123\xFF456"]];
        }
        yield 'phone too short' => [['contactPhone' => '12']];

        // PHP would roll this one over to March 2.
        yield 'a day that does not exist' => [['birthDate' => '2026-02-30']];
        yield 'no leap year' => [['birthDate' => '2023-02-29']];
        yield 'month 13' => [['birthDate' => '1990-13-01']];
        yield 'another format' => [['birthDate' => '17/05/1990']];
        yield 'no leading zeros' => [['birthDate' => '1990-5-17']];
        yield 'a time too' => [['birthDate' => '1990-05-17T00:00:00Z']];
        yield 'a line break after the date' => [['birthDate' => "1990-05-17\n"]];
        yield 'too early' => [['birthDate' => '1899-12-31']];
        // Two days ahead, so that midnight passing during the run doesn't matter.
        yield 'in the future' => [['birthDate' => (new \DateTimeImmutable('+2 days', new \DateTimeZone('UTC')))->format('Y-m-d')]];
        yield 'date missing' => [['birthDate' => null]];
        yield 'date not a string' => [['birthDate' => 19900517]];

        foreach (['missing' => null, 'false' => false, 'the number 1' => 1, 'the text true' => 'true'] as $label => $value) {
            yield "waiver $label" => [['waiverAccepted' => $value]];
        }
    }

    public function testRefusesABodyOfAnotherShape(): void
    {
        $body = $this->body();

        self::assertNull(ParticipantDetails::fromArray([]));
        self::assertNull(ParticipantDetails::fromArray(['participant' => 'Ana Lima'] + $body));
        self::assertNull(ParticipantDetails::fromArray(['participant' => ['emergencyContact' => 'Rui Lima'] + $body['participant']] + $body));
    }

    public function testNormalizedNameIgnoresCaseSpacingAndAccentEncoding(): void
    {
        self::assertSame('ana lima', $this->normalized('  ANA   Lima '));
        self::assertSame('ana lima', $this->normalized("Ana\u{00A0}\u{3000}Lima"));

        // "é" as one code point, and as "e" followed by a combining accent.
        self::assertSame($this->normalized("Jos\u{00E9}"), $this->normalized("Jose\u{0301}"));
        self::assertSame($this->normalized("Jos\u{00E9}"), $this->normalized("JOSE\u{0301}"));
        self::assertNotSame($this->normalized('Jose'), $this->normalized('José'));
    }

    public function testNormalizedNameIgnoresCaseInLettersWithUnusualCapitals(): void
    {
        self::assertSame($this->normalized('Groß'), $this->normalized('GROSS'));
        // A Greek sigma is written differently at the end of a word.
        self::assertSame($this->normalized('Νίκος'), $this->normalized('ΝΊΚΟΣ'));
        // The small letter exists as one code point, the capital only as two.
        self::assertSame($this->normalized("\u{01F0}"), $this->normalized("J\u{030C}"));
    }

    private function normalized(string $name): string
    {
        return ParticipantDetails::fromArray($this->body(['name' => $name]))->normalizedName;
    }

    /**
     * A valid body of POST /orders/{id}/payments, with some values replaced.
     *
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function body(array $changes = []): array
    {
        $values = $changes + [
            'name' => 'Ana Lima',
            'birthDate' => '1990-05-17',
            'contactName' => 'Rui Lima',
            'contactPhone' => '555-0100',
            'waiverAccepted' => true,
        ];

        return [
            'participant' => [
                'name' => $values['name'],
                'birthDate' => $values['birthDate'],
                'emergencyContact' => ['name' => $values['contactName'], 'phone' => $values['contactPhone']],
            ],
            'waiverAccepted' => $values['waiverAccepted'],
        ];
    }
}
