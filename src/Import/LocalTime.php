<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Dates in the file: ISO-8601 in Auckland local time, with no offset.
 */
final class LocalTime
{
    private const string ZONE = 'Pacific/Auckland';

    private const string PATTERN = '/\A([1-9]\d{3}-\d\d-\d\d)[T ](\d\d:\d\d)(?::(\d\d)(?:\.(\d{1,6})\d*)?)?\z/';

    /**
     * @return DateTimeImmutable|null Null when the value isn't a date and time that exists in Auckland
     */
    public static function toUtc(string $value): ?DateTimeImmutable
    {
        if (preg_match(self::PATTERN, $value, $parts) !== 1) {
            return null;
        }

        $seconds = $parts[3] ?? '00';
        $fraction = $parts[4] ?? '0';
        $local = "{$parts[1]} {$parts[2]}:{$seconds}";
        $auckland = new DateTimeZone(self::ZONE);
        $time = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', "{$local}.{$fraction}", $auckland);

        // PHP rolls impossible values over: 30 February becomes 2 March, and a time
        // that the clocks skip moves forward an hour. Neither survives a round trip.
        if ($time === false || $time->format('Y-m-d H:i:s') !== $local) {
            return null;
        }

        $utc = $time->setTimezone(new DateTimeZone('UTC'));
        $hourEarlier = $utc->modify('-1 hour');

        // When the clocks go back, an hour happens twice and PHP picks the second one. We want the first.
        return $hourEarlier->setTimezone($auckland)->format('Y-m-d H:i:s') === $local ? $hourEarlier : $utc;
    }
}
