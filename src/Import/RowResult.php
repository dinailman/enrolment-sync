<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * What an import does with one data row.
 */
final readonly class RowResult
{
    /**
     * @param string|null $problem More detail than the reason, for people to read
     * @param list<string> $changes The columns that an update changes
     * @param string|null $email Normalised, or null when it is empty, invalid or unreadable
     * @param string|null $courseCode Normalised, or null when it is empty or unreadable
     */
    public function __construct(
        public int $line,
        public Action $action,
        public Reason $reason,
        public ?string $problem,
        public array $changes,
        public ?string $email,
        public ?string $courseCode,
    ) {
    }
}
