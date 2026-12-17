<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;

/**
 * A row that failed validation.
 */
final readonly class RejectedRow
{
    /**
     * @param string $problem What is wrong, for people to read
     * @param string|null $email Normalised, or null when it is empty, invalid or unreadable
     * @param string|null $courseCode Normalised, or null when it is empty, too long or unreadable
     * @param DateTimeImmutable|null $sourceUpdatedAt In UTC, or null when it is empty, invalid or unreadable
     */
    public function __construct(
        public Reason $reason,
        public string $problem,
        public ?string $email,
        public ?string $courseCode,
        public ?DateTimeImmutable $sourceUpdatedAt,
    ) {
    }
}
