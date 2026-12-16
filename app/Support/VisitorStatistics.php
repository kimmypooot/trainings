<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The visitor tally broken down by day, month, quarter and year.
 *
 * A read model over `site_visit_days`, which VisitorCounter writes one row per
 * day into. Every coarser period is a sum of days, so there is nothing here to
 * keep in step with anything else.
 *
 * The grouping is done in PHP rather than with YEAR()/MONTH() in SQL: a year is
 * at most 366 rows, which is nothing to carry, and it keeps the arithmetic off
 * any one database's date functions.
 *
 * Periods stop at today. A chart of this month that runs on to the 30th draws
 * a cliff to zero across days that have not happened, which reads as the site
 * going dark rather than as the future.
 *
 * The all-time figure is still `site_visits`, not a sum of days, because visits
 * counted before daily tracking began are real and have no date. `untracked` is
 * that difference, stated rather than hidden, so the yearly rows not adding up
 * to the all-time tile has an explanation on the page.
 */
class VisitorStatistics
{
    /**
     * @return array{today: int, yesterday: int, month: int, last_month: int, quarter: int, year: int, all_time: int, untracked: int, tracking_since: ?string}
     */
    public static function summary(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        $allTime = VisitorCounter::total();
        $tracked = self::sumBetween(CarbonImmutable::create(1970), $now);
        $since = DB::table('site_visit_days')->min('day');

        return [
            'today' => self::sumBetween($now, $now),
            'yesterday' => self::sumBetween($now->subDay(), $now->subDay()),
            'month' => self::sumBetween($now->startOfMonth(), $now),
            'last_month' => self::sumBetween($now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()),
            'quarter' => self::sumBetween($now->startOfQuarter(), $now),
            'year' => self::sumBetween($now->startOfYear(), $now),
            'all_time' => max($allTime, $tracked),
            'untracked' => max(0, $allTime - $tracked),
            'tracking_since' => $since === null ? null : CarbonImmutable::parse($since)->format('j F Y'),
        ];
    }

    /**
     * One row per day of the given month, up to today.
     *
     * @return list<array{key: string, label: string, value: int}>
     */
    public static function daily(int $year, int $month, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $start = CarbonImmutable::create($year, $month, 1)->startOfDay();
        $end = $start->endOfMonth()->min($now);
        $days = self::days($start, $end);

        $rows = [];

        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $rows[] = [
                'key' => $day->toDateString(),
                'label' => $day->format('D, j M'),
                'value' => $days[$day->toDateString()] ?? 0,
            ];
        }

        return $rows;
    }

    /**
     * One row per month of the given year, up to the current month.
     *
     * @return list<array{key: string, label: string, value: int}>
     */
    public static function monthly(int $year, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $byMonth = self::sumBy(self::yearOfDays($year, $now), fn (string $day) => (int) substr($day, 5, 2));
        $last = $year === $now->year ? $now->month : 12;

        $rows = [];

        for ($month = 1; $month <= $last; $month++) {
            $rows[] = [
                'key' => sprintf('%04d-%02d', $year, $month),
                'label' => CarbonImmutable::create($year, $month, 1)->format('F'),
                'value' => $byMonth[$month] ?? 0,
            ];
        }

        return $rows;
    }

    /**
     * One row per quarter of the given year, up to the current quarter.
     *
     * @return list<array{key: string, label: string, value: int}>
     */
    public static function quarterly(int $year, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $byQuarter = self::sumBy(
            self::yearOfDays($year, $now),
            fn (string $day) => intdiv((int) substr($day, 5, 2) - 1, 3) + 1,
        );
        $last = $year === $now->year ? $now->quarter : 4;

        $months = [1 => 'Jan – Mar', 2 => 'Apr – Jun', 3 => 'Jul – Sep', 4 => 'Oct – Dec'];
        $rows = [];

        for ($quarter = 1; $quarter <= $last; $quarter++) {
            $rows[] = [
                'key' => "{$year}-Q{$quarter}",
                'label' => "Q{$quarter} ({$months[$quarter]})",
                'value' => $byQuarter[$quarter] ?? 0,
            ];
        }

        return $rows;
    }

    /**
     * One row per year from the first tracked year to this one.
     *
     * @return list<array{key: string, label: string, value: int}>
     */
    public static function yearly(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $first = self::firstYear($now);
        $byYear = self::sumBy(
            self::days(CarbonImmutable::create($first), $now),
            fn (string $day) => (int) substr($day, 0, 4),
        );

        $rows = [];

        for ($year = $first; $year <= $now->year; $year++) {
            $rows[] = ['key' => (string) $year, 'label' => (string) $year, 'value' => $byYear[$year] ?? 0];
        }

        return $rows;
    }

    /**
     * The years a picker may offer, newest first.
     *
     * @return list<int>
     */
    public static function years(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        return range($now->year, self::firstYear($now));
    }

    private static function firstYear(CarbonImmutable $now): int
    {
        $since = DB::table('site_visit_days')->min('day');

        return $since === null ? $now->year : min($now->year, (int) substr((string) $since, 0, 4));
    }

    /**
     * @return array<string, int>
     */
    private static function yearOfDays(int $year, CarbonImmutable $now): array
    {
        $start = CarbonImmutable::create($year);

        return self::days($start, $start->endOfYear()->min($now));
    }

    /**
     * Visits per day between two dates inclusive, keyed `Y-m-d`.
     *
     * @return array<string, int>
     */
    private static function days(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return DB::table('site_visit_days')
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->pluck('total', 'day')
            ->mapWithKeys(fn ($total, $day) => [substr((string) $day, 0, 10) => (int) $total])
            ->all();
    }

    private static function sumBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) DB::table('site_visit_days')
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->sum('total');
    }

    /**
     * @param  array<string, int>  $days
     * @param  callable(string): int  $bucket
     * @return array<int, int>
     */
    private static function sumBy(array $days, callable $bucket): array
    {
        $sums = [];

        foreach ($days as $day => $total) {
            $key = $bucket((string) $day);
            $sums[$key] = ($sums[$key] ?? 0) + $total;
        }

        return $sums;
    }
}
