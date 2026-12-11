<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Leave-year arithmetic. leave_balances.fy = the calendar year the leave year
 * ENDS in. With year_start_month = 1 (default) leave year 2026 = Jan..Dec 2026;
 * with 4 it would be Apr-2025..Mar-2026.
 */
class LeaveYear
{
    public static function startMonth(): int
    {
        return max(1, min(12, (int) config('hreasy.leave.year_start_month', 1)));
    }

    /** Leave year a wage period (year, month) belongs to. */
    public static function forPeriod(int $year, int $month): int
    {
        $s = self::startMonth();

        return ($s > 1 && $month >= $s) ? $year + 1 : $year;
    }

    public static function current(?Carbon $on = null): int
    {
        $on ??= now();

        return self::forPeriod($on->year, $on->month);
    }

    /** [start, end] dates of the leave year. */
    public static function window(int $leaveYear): array
    {
        $s     = self::startMonth();
        $start = Carbon::create($s > 1 ? $leaveYear - 1 : $leaveYear, $s, 1)->startOfDay();

        return [$start, $start->copy()->addYear()->subDay()->endOfDay()];
    }

    /** [fromKey, toKey] as year*12+month, for leave_ledger period filters. */
    public static function periodKeys(int $leaveYear): array
    {
        [$from, $to] = self::window($leaveYear);

        return [$from->year * 12 + $from->month, $to->year * 12 + $to->month];
    }

    /** Last wage month (1-12) of the leave year — the year-end month. */
    public static function endMonth(): int
    {
        $s = self::startMonth();

        return $s === 1 ? 12 : $s - 1;
    }

    /** "2026" or "2026-27" for display. */
    public static function label(int $leaveYear): string
    {
        [$from, $to] = self::window($leaveYear);

        return $from->year === $to->year
            ? (string) $from->year
            : $from->year . '-' . substr((string) $to->year, -2);
    }
}
