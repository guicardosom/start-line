<?php

namespace App\Registration;

use Symfony\Component\String\UnicodeString;

use function Symfony\Component\String\u;

/**
 * Checked details of the person who will run (RUN-4).
 *
 * The private constructor makes fromArray() the only way to get one, so the checks can't
 * be skipped.
 */
final readonly class ParticipantDetails
{
    private const NAME_MAX = 200;
    private const PHONE_MIN = 3;
    private const PHONE_MAX = 30;
    private const EARLIEST_BIRTH_DATE = '1900-01-01';

    /**
     * @param string $normalizedName Equal for names that differ only in case, spacing or how
     *                               an accent is encoded (SYS-2).
     * @param string $birthDate      YYYY-MM-DD.
     */
    private function __construct(
        public string $name,
        public string $normalizedName,
        public string $birthDate,
        public string $emergencyContactName,
        public string $emergencyContactPhone,
    ) {
    }

    /**
     * Reads the details from the decoded body of a payment request.
     *
     * @param array<mixed> $data The whole body: "participant" with "name", "birthDate" and
     *                           "emergencyContact" ("name" and "phone"), next to
     *                           "waiverAccepted". Other keys are ignored.
     *
     * @return self|null Null if anything is missing or invalid, or the waiver isn't accepted.
     */
    public static function fromArray(#[\SensitiveParameter] array $data): ?self
    {
        // "??" also covers a missing key at any level, without a warning.
        $name = self::text($data['participant']['name'] ?? null, 1, self::NAME_MAX);
        $birthDate = self::birthDate($data['participant']['birthDate'] ?? null);
        $contactName = self::text($data['participant']['emergencyContact']['name'] ?? null, 1, self::NAME_MAX);
        $contactPhone = self::text($data['participant']['emergencyContact']['phone'] ?? null, self::PHONE_MIN, self::PHONE_MAX);

        if (null === $name || null === $birthDate || null === $contactName || null === $contactPhone || true !== ($data['waiverAccepted'] ?? null)) {
            return null;
        }

        return new self($name, self::normalize($name), $birthDate, $contactName, $contactPhone);
    }

    private static function text(#[\SensitiveParameter] mixed $value, int $min, int $max): ?string
    {
        // PostgreSQL refuses a NUL character, which would be a 500. preg_match() returns 0
        // when there is no control character, and false for text that isn't valid UTF-8.
        if (!\is_string($value) || 0 !== preg_match('/\p{Cc}/u', $value)) {
            return null;
        }

        // The mb_ functions work on characters, where trim() and strlen() work on bytes.
        $value = mb_trim($value);
        $length = mb_strlen($value);

        return $length >= $min && $length <= $max ? $value : null;
    }

    private static function birthDate(#[\SensitiveParameter] mixed $value): ?string
    {
        if (!\is_string($value) || 1 !== preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts)) {
            return null;
        }

        // DateTimeImmutable would roll 2026-02-30 over to March 2 instead of failing.
        if (!checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        // In this format, alphabetical order is date order.
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');

        return $value >= self::EARLIEST_BIRTH_DATE && $value <= $today ? $value : null;
    }

    private static function normalize(#[\SensitiveParameter] string $name): string
    {
        // Accents are split off (NFD) before the case is removed and joined again (NFC)
        // after it, because some letters have an accented form in one case only.
        $decomposed = u($name)->normalize(UnicodeString::NFD)->toString();

        // Case folding, not lower case, which would keep "ß" and "SS" apart.
        return u(mb_convert_case($decomposed, \MB_CASE_FOLD, 'UTF-8'))
            ->normalize(UnicodeString::NFC)
            ->replaceMatches('/\s+/', ' ')
            ->toString();
    }
}
