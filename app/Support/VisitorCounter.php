<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * A single-row counter for the footer's visitor tally.
 *
 * Counted once per session rather than per request, matching how the RO VIII
 * portal behaves, so a refresh does not inflate the number.
 *
 * Each counted visit is also filed under its day in `site_visit_days`, which is
 * what VisitorStatistics breaks down by month, quarter and year.
 */
class VisitorCounter
{
    private const KEY = 'site';

    private const SESSION_FLAG = 'visitor_counted';

    public static function total(): int
    {
        return (int) DB::table('site_visits')->where('key', self::KEY)->value('total');
    }

    public static function countOnce(): int
    {
        if (session(self::SESSION_FLAG)) {
            return self::total();
        }

        // insertOrIgnore, not upsert: an upsert with no update columns degrades
        // to a plain insert and collides on the primary key after the first row.
        DB::table('site_visits')->insertOrIgnore([
            'key' => self::KEY,
            'total' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('site_visits')->where('key', self::KEY)->increment('total', 1, ['updated_at' => now()]);

        // The same visit, on the day it happened — the breakdown behind
        // /admin/visitors. In the application timezone, so "today" is Manila's
        // today and not UTC's, which would file every visit before 8 AM under
        // the day before.
        $day = now()->toDateString();

        DB::table('site_visit_days')->insertOrIgnore([
            'day' => $day,
            'total' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('site_visit_days')->where('day', $day)->increment('total', 1, ['updated_at' => now()]);

        session([self::SESSION_FLAG => true]);

        return self::total();
    }
}
