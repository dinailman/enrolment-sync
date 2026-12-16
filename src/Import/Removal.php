<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * A stored enrolment that is not in the file.
 */
final readonly class Removal
{
    /**
     * @param string|null $skippedBecause Why it is kept after all, or null when it will be removed
     */
    public function __construct(
        public string $email,
        public string $courseCode,
        public Role $role,
        public ?string $skippedBecause,
    ) {
    }
}
