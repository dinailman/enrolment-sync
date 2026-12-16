<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;

/**
 * A valid row with every value normalised. Dates are in UTC.
 */
final readonly class Enrolment
{
    public function __construct(
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public Role $role,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public Status $status,
        public DateTimeImmutable $sourceUpdatedAt,
    ) {
    }
}
