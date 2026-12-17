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
     * @param string|null $name First and last name, normalised, or null when the row failed validation
     * @param string|null $email Normalised, or null when it is empty, invalid or unreadable
     * @param string|null $courseCode Normalised, or null when it is empty, too long or unreadable
     * @param Role|null $role Null when the row failed validation
     */
    public function __construct(
        public int $line,
        public Action $action,
        public Reason $reason,
        public ?string $problem,
        public array $changes,
        public ?string $name,
        public ?string $email,
        public ?string $courseCode,
        public ?Role $role,
    ) {
    }
}
