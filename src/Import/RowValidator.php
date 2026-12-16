<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvRow;

/**
 * Normalises one row, or reports the first thing that is wrong with it.
 */
final class RowValidator
{
    public static function validate(CsvRow $row): Enrolment|RejectedRow
    {
        $result = $row->problem === null ? self::validateValues($row->values) : null;

        if ($result instanceof Enrolment || ($result !== null && $row->doubt === null)) {
            return $result;
        }

        // Nothing in this row can be trusted, not even whose enrolment it is.
        return new RejectedRow(Reason::MissingField, $row->problem ?? (string) $row->doubt, null, null, null);
    }

    /**
     * @param array<string, string> $values
     */
    private static function validateValues(array $values): Enrolment|RejectedRow
    {
        $values = array_map(mb_trim(...), $values);
        $email = self::normaliseEmail($values['email']);
        $courseCode = $values['course_code'] === '' ? null : $values['course_code'];
        $reject = static fn (Reason $reason, string $problem): RejectedRow => new RejectedRow(
            $reason,
            $problem,
            $email,
            $courseCode,
            LocalTime::toUtc($values['source_updated_at']),
        );

        $empty = array_keys($values, '', true);

        if ($empty !== [] || $courseCode === null) {
            return $reject(Reason::MissingField, 'no value for ' . implode(', ', $empty));
        }

        $role = Role::tryFrom(strtolower($values['role']));

        if ($role === null) {
            return $reject(Reason::MissingField, 'unknown role ' . self::quote($values['role']));
        }

        $status = Status::tryFrom(strtolower($values['status']));

        if ($status === null) {
            return $reject(Reason::MissingField, 'unknown status ' . self::quote($values['status']));
        }

        if ($email === null) {
            return $reject(Reason::InvalidEmail, 'invalid email ' . self::quote($values['email']));
        }

        $dates = [];

        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $column) {
            $dates[$column] = LocalTime::toUtc($values[$column])
                ?? $reject(Reason::BadDate, "invalid {$column} " . self::quote($values[$column]));

            if ($dates[$column] instanceof RejectedRow) {
                return $dates[$column];
            }
        }

        if ($dates['ends_at'] < $dates['starts_at']) {
            return $reject(
                Reason::EndsBeforeStart,
                "ends_at {$values['ends_at']} is before starts_at {$values['starts_at']}",
            );
        }

        return new Enrolment(
            $email,
            PersonName::normalise($values['first_name']),
            PersonName::normalise($values['last_name']),
            $courseCode,
            $role,
            $dates['starts_at'],
            $dates['ends_at'],
            $status,
            $dates['source_updated_at'],
        );
    }

    private static function normaliseEmail(string $email): ?string
    {
        $email = strtolower($email);

        // filter_var accepts a second @ inside a quoted local part.
        return substr_count($email, '@') === 1 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            ? $email
            : null;
    }

    private static function quote(string $value): string
    {
        return '"' . mb_strimwidth($value, 0, 80, '…') . '"';
    }
}
