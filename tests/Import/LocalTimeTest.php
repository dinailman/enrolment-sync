<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\LocalTime;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class LocalTimeTest extends TestCase
{
    #[TestWith(['2026-03-11T09:00:00', '2026-03-10 20:00:00.000000'], 'summer time')]
    #[TestWith(['2026-07-01T09:00:00', '2026-06-30 21:00:00.000000'], 'standard time')]
    #[TestWith(['2026-03-11 09:00:00', '2026-03-10 20:00:00.000000'], 'space instead of T')]
    #[TestWith(['2026-03-11T09:00', '2026-03-10 20:00:00.000000'], 'no seconds')]
    #[TestWith(['2026-03-11T09:00:00.25', '2026-03-10 20:00:00.250000'], 'fraction')]
    #[TestWith(['2026-03-11T09:00:00.1234567', '2026-03-10 20:00:00.123456'], 'seven digit fraction')]
    #[TestWith(['2028-02-29T09:00:00', '2028-02-28 20:00:00.000000'], 'leap day')]
    #[TestWith(['2026-04-05T02:30:00', '2026-04-04 13:30:00.000000'], 'happens twice: the earlier one')]
    #[TestWith(['2026-09-27T01:59:59', '2026-09-26 13:59:59.000000'], 'just before the clocks go forward')]
    #[TestWith(['2026-09-27T03:00:00', '2026-09-26 14:00:00.000000'], 'just after the clocks go forward')]
    public function testConvertsAucklandTimeToUtc(string $value, string $utc): void
    {
        $time = LocalTime::toUtc($value);

        self::assertSame("{$utc} UTC", $time?->format('Y-m-d H:i:s.u e'));
    }

    #[TestWith(['2026-02-30'], 'impossible date without a time')]
    #[TestWith(['2026-02-30T09:00:00'], '30 February')]
    #[TestWith(['2026-02-29T09:00:00'], '29 February outside a leap year')]
    #[TestWith(['2026-13-01'], 'impossible month without a time')]
    #[TestWith(['2026-13-01T09:00:00'], 'month 13')]
    #[TestWith(['2026-00-10T09:00:00'], 'month 0')]
    #[TestWith(['2026-03-11T25:00'], 'hour 25')]
    #[TestWith(['2026-03-11T24:00:00'], 'hour 24')]
    #[TestWith(['2026-03-11T09:60'], 'minute 60')]
    #[TestWith(['2026-03-11T09:00:60'], 'second 60')]
    #[TestWith(['2026-03-11'], 'no time')]
    #[TestWith(['2026-03-11T09:00:00Z'], 'Z')]
    #[TestWith(['2026-03-11T09:00:00+13:00'], 'offset')]
    #[TestWith(['2026-03-11  09:00:00'], 'two spaces')]
    #[TestWith(["2026-03-11T09:00:00\n"], 'line break')]
    #[TestWith(['2026-09-27T02:00:00'], 'first second the clocks skip')]
    #[TestWith(['2026-09-27T02:59:59'], 'last second the clocks skip')]
    #[TestWith(['0000-01-01T00:00:00'], 'year 0')]
    #[TestWith(['11/03/2026 09:00'], 'other format')]
    #[TestWith(['tomorrow'], 'word')]
    #[TestWith([''], 'empty')]
    public function testRejectsAnythingElse(string $value): void
    {
        self::assertNull(LocalTime::toUtc($value));
    }
}
