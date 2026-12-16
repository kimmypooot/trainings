<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\VisitorStatistics;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The footer's visitor tally, broken down by day, month, quarter and year.
 *
 * Superadmin only, beside the other site-level screens (maintenance, office
 * details): it is a figure about the site, not about any training or office.
 *
 * All four breakdowns ship on every load and the tabs switch between them in
 * the browser — together they are a few dozen integers. Only the two pickers
 * go back to the server: `month` narrows the daily view, `year` the monthly
 * and quarterly ones. Either is clamped to a period that has happened, so a
 * hand-edited query string gets the nearest real period rather than an error.
 */
class VisitorController extends Controller
{
    public function index(Request $request): Response
    {
        $now = CarbonImmutable::now();
        $years = VisitorStatistics::years($now);

        $year = (int) $request->query('year', (string) $now->year);
        $year = in_array($year, $years, true) ? $year : $now->year;

        [$monthYear, $month] = $this->month($request->string('month')->toString(), $years, $now);

        return Inertia::render('Admin/Visitors', [
            'summary' => VisitorStatistics::summary($now),
            'daily' => VisitorStatistics::daily($monthYear, $month, $now),
            'monthly' => VisitorStatistics::monthly($year, $now),
            'quarterly' => VisitorStatistics::quarterly($year, $now),
            'yearly' => VisitorStatistics::yearly($now),
            'filters' => [
                'month' => sprintf('%04d-%02d', $monthYear, $month),
                'year' => $year,
            ],
            'years' => $years,
            'limits' => [
                'month_min' => sprintf('%04d-01', min($years)),
                'month_max' => $now->format('Y-m'),
            ],
        ]);
    }

    /**
     * The month the daily view shows, as `[year, month]`.
     *
     * @param  list<int>  $years
     * @return array{0: int, 1: int}
     */
    private function month(string $value, array $years, CarbonImmutable $now): array
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $value, $match) === 1) {
            $year = (int) $match[1];
            $month = (int) $match[2];
            $inFuture = $year > $now->year || ($year === $now->year && $month > $now->month);

            if ($month >= 1 && $month <= 12 && in_array($year, $years, true) && ! $inFuture) {
                return [$year, $month];
            }
        }

        return [$now->year, $now->month];
    }
}
