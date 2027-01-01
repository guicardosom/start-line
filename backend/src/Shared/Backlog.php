<?php

namespace App\Shared;

/**
 * How much of one kind of work is waiting for a worker, and for how long (NFR-12).
 */
final readonly class Backlog
{
    /**
     * @param int|null $oldestSeconds Age of the oldest item, counted from when it was saved.
     *                                Null if nothing is waiting.
     */
    private function __construct(
        public int $count,
        public ?int $oldestSeconds,
    ) {
    }

    /**
     * @param array{count: int, oldest: string|null} $row The number of waiting rows, and the
     *                                                     smallest created_at among them.
     */
    public static function fromRow(array $row, \DateTimeImmutable $now): self
    {
        return new self(
            $row['count'],
            null === $row['oldest'] ? null : $now->getTimestamp() - (new \DateTimeImmutable($row['oldest']))->getTimestamp(),
        );
    }
}
