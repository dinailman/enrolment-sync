<?php

/**
 * Writes a messy enrolment CSV to stdout, for trying out large imports:
 *
 *     php scripts/generate.php 200000 > /tmp/messy.csv
 *
 * The same number of rows always gives the same file.
 */

declare(strict_types=1);

use Random\Engine\Mt19937;
use Random\Randomizer;

$rows = filter_var($argv[1] ?? '200000', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($rows === false || $argc > 2) {
    fwrite(STDERR, "Usage: php scripts/generate.php [rows]\n");
    exit(1);
}

$random = new Randomizer(new Mt19937(20261216));
$pick = static fn (array $values): string => $values[$random->getInt(0, count($values) - 1)];

$firstNames = ['Aroha', 'Wiremu', 'Linh', 'OMAR', 'priya', ' Sofia ', 'Mei', "N\u{101}era", 'Mary  Jane'];
$lastNames = ["O'Brien", "O'BRIEN", 'Smith-Jones', 'nakamura', 'GARCIA', 'de Vries', "M\u{101}kere", 'McDonald'];
$roles = ['student', 'student', 'student', 'teacher', 'assistant', 'Student', 'TEACHER'];
$otherRole = ['student' => 'teacher', 'teacher' => 'assistant', 'assistant' => 'student'];
$notes = ['', '', '', 'Transferred from campus B; confirm with registrar.', "\"Two\nlines, with a comma\""];
$previous = null;

echo "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes,campus\r\n";

for ($row = 0; $row < $rows; $row++) {
    // Three courses per person, so that no two rows repeat each other by accident.
    $person = intdiv($row, 3);
    $record = [
        'email' => "user{$person}@example.com",
        'first_name' => $pick($firstNames),
        'last_name' => $pick($lastNames),
        'course_code' => sprintf('CRS%03d', ($person + $row % 3 * 50) % 150),
        'role' => $pick($roles),
        'starts_at' => sprintf('2026-03-%02dT09:00:00', $random->getInt(1, 28)),
        'ends_at' => sprintf('2026-11-%02dT17:00:00', $random->getInt(1, 28)),
        'status' => $pick(['active', 'active', 'active', 'suspended', 'Active']),
        'source_updated_at' => sprintf('2026-02-%02dT08:00:00', $random->getInt(1, 28)),
        'notes' => $pick($notes),
        'campus' => $pick(['North', 'South', '']),
    ];
    $problem = $random->getInt(1, 1000);

    if ($problem <= 20) {
        $record['email'] = $pick(['user@example.com@example.com', 'user.example.com', 'user @example.com']);
    } elseif ($problem <= 40) {
        $record['starts_at'] = $pick(['2026-02-30T09:00:00', '11/03/2026 09:00', '2026-03-11T09:00:00Z', '2026-03-11']);
    } elseif ($problem <= 50) {
        $record[$pick(['first_name', 'last_name', 'role', 'status'])] = '';
    } elseif ($problem <= 55) {
        $record['ends_at'] = '2025-11-11T17:00:00';
    } elseif ($problem <= 85 && $previous !== null) {
        $record = $previous;
    } elseif ($problem <= 95 && $previous !== null) {
        $record = array_replace($previous, ['source_updated_at' => '2026-01-01T08:00:00']);
    } elseif ($problem <= 105 && $previous !== null) {
        $record = array_replace($previous, ['role' => $otherRole[strtolower($previous['role'])] ?? 'student']);
    } elseif ($problem <= 300) {
        $record['email'] = strtoupper($record['email']);
    }

    $previous = $record;
    echo implode(',', $record), "\r\n";
}
