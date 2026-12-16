<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

/**
 * Builds small CSV files, so a test only mentions the values it is about.
 */
final class EnrolmentCsv
{
    private const string HEADER =
        'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    /**
     * @param string $name First and last name, with a comma in between
     */
    public static function row(
        string $email,
        string $course = 'ENG120',
        string $role = 'student',
        string $status = 'active',
        string $starts = '2026-03-11',
        string $ends = '2026-11-11',
        string $updated = '2026-02-11',
        string $name = 'Ann,Lee',
    ): string {
        return "{$email},{$name},{$course},{$role},{$starts}T09:00:00,{$ends}T17:00:00,{$status},{$updated}T08:00:00";
    }

    public static function write(string $path, string ...$records): void
    {
        file_put_contents($path, implode("\n", [self::HEADER, ...$records]) . "\n");
    }
}
