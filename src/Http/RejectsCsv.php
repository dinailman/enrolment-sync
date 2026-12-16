<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Csv\EnrolmentCsvReader;

/**
 * The skipped and conflict rows as they were in the uploaded file, with what is wrong with them.
 */
final class RejectsCsv
{
    /**
     * @param resource $output
     * @param iterable<array<string, mixed>> $rejects Results of the rows to write, in line order
     */
    public static function write($output, EnrolmentCsvReader $reader, iterable $rejects): void
    {
        $columns = $reader->columnNames();
        $rows = $reader->rows();
        self::writeRecord($output, [...$columns, 'line', 'action', 'reason', 'problem']);

        foreach ($rejects as $reject) {
            while ($rows->current()->line < $reject['line']) {
                $rows->next();
            }

            self::writeRecord($output, [
                ...self::fit($rows->current()->fields, count($columns)),
                (string) $reject['line'],
                $reject['action'],
                $reject['reason'],
                (string) $reject['problem'],
            ]);
        }
    }

    /**
     * Keeps the added columns in place when a row has too few or too many fields.
     *
     * @param list<string> $fields
     * @return list<string>
     */
    private static function fit(array $fields, int $width): array
    {
        while (count($fields) > $width && trim($fields[array_key_last($fields)]) === '') {
            array_pop($fields);
        }

        if (count($fields) > $width) {
            $fields[$width - 1] = implode(',', array_slice($fields, $width - 1));
        }

        return array_pad(array_slice($fields, 0, $width), $width, '');
    }

    /**
     * @param resource $output
     * @param list<string> $fields
     */
    private static function writeRecord($output, array $fields): void
    {
        $readable = array_map(
            static fn (string $field): string => str_replace("\0", '�', mb_scrub($field, 'UTF-8')),
            $fields,
        );
        fputcsv($output, $readable, ',', '"', '', "\r\n");
    }
}
