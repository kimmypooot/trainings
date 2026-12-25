<?php

namespace App\Support;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Enums\TrainingMode;
use App\Enums\TrainingStatus;
use App\Models\FieldOffice;
use App\Models\Training;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Participants per training, broken down by field office.
 *
 * Ported from OTRS's `fo-breakdown.php`: every training, how many of one
 * office's people (or everyone's) are on it, and where each of them stands on
 * the fee. HRD used it to see which office had filled which run and who still
 * owed; the Field Office uses the same screen for its own people.
 *
 * The columns are OTRS's, in TRAINS's words: Paid, For Verification, Promissory
 * Note and Pending are the four payment states the roster shows
 * (RosterFilter::paymentState), Free is a slot on a training with no fee, and
 * Waitlisted and Cancelled are counted beside them rather than inside Total —
 * Total is the people who hold a slot, which is what "pax" meant there.
 *
 * Every figure is one aggregate query, grouped in the database. The payment
 * states are spelled out here in SQL in the same precedence order the roster
 * applies in PHP — cleared money wins, then a proof waiting, then a standing
 * note, then nothing — and RosterPaymentDeskTest/TrainingBreakdownTest are what
 * keep the two from disagreeing.
 *
 * Field-office scoping is applied by the caller through `office`: a scoped
 * user's office is forced, never chosen, and an unassigned one resolves to 0,
 * which matches nobody — failing closed like every other list.
 */
class TrainingBreakdown
{
    public const PER_PAGE = 25;

    /** The count columns, in display order, with their headings. */
    public const COLUMNS = [
        'total' => 'Total Pax',
        'paid' => 'Paid',
        'for_verification' => 'For Verification',
        'promissory' => 'Promissory Note',
        'unpaid' => 'Pending',
        'free' => 'Free',
        'waitlisted' => 'Waitlisted',
        'cancelled' => 'Cancelled',
    ];

    /**
     * The filters this request asks for, with a scoped user's office forced.
     *
     * @return array{search: string, mode: string, office: int|null, training: int|null}
     */
    public static function filtersFrom(Request $request): array
    {
        $scoped = $request->user()->scopedFieldOfficeId();
        $mode = $request->string('mode')->toString();

        return [
            'search' => $request->string('search')->toString(),
            'mode' => TrainingMode::tryFrom($mode) ? $mode : '',
            'office' => $scoped ?? ($request->integer('office') ?: null),
            // One training picked: the table turns round to one row per office.
            'training' => $request->integer('training') ?: null,
        ];
    }

    /**
     * Trainings with their counts, filtered — ready to paginate or stream.
     *
     * @param  array{search: string, mode: string, office: int|null, training?: int|null}  $filters
     * @return Builder<Training>
     */
    public static function query(array $filters, bool $withMode = true): Builder
    {
        $counts = self::counts($filters['office']);

        return Training::query()
            ->leftJoinSub($counts, 'c', 'c.training_id', '=', 'trainings.id')
            ->select('trainings.*')
            ->addSelect(array_map(
                fn (string $column) => DB::raw("COALESCE(c.{$column}, 0) as {$column}"),
                array_keys(self::COLUMNS),
            ))
            // A draft was never offered to anybody, so it has no one to count.
            ->where('trainings.status', '!=', TrainingStatus::Draft->value)
            // One office's view lists only the runs that office has people on,
            // as OTRS's did; the consolidated view lists every run.
            ->when($filters['office'] !== null, fn ($query) => $query->whereNotNull('c.training_id'))
            ->when($withMode && $filters['mode'] !== '', fn ($query) => $query->where('trainings.mode', $filters['mode']))
            ->when($filters['search'] !== '', fn ($query) => $query->where('trainings.title', 'like', '%'.$filters['search'].'%'))
            ->orderByDesc('trainings.starts_at')
            ->orderByDesc('trainings.id');
    }

    /**
     * The column totals across every training the filters match.
     *
     * @param  array{search: string, mode: string, office: int|null, training?: int|null}  $filters
     * @return array<string, int>
     */
    public static function totals(array $filters): array
    {
        $row = (array) DB::query()
            ->fromSub(self::query($filters)->reorder(), 'rows')
            ->selectRaw(implode(', ', array_map(
                fn (string $column) => "COALESCE(SUM({$column}), 0) as {$column}",
                array_keys(self::COLUMNS),
            )))
            ->first();

        return array_map('intval', array_merge(array_fill_keys(array_keys(self::COLUMNS), 0), $row));
    }

    /**
     * How many trainings each mode tab holds, under every filter but the mode.
     *
     * @param  array{search: string, mode: string, office: int|null, training?: int|null}  $filters
     * @return array<string, int>
     */
    public static function modeCounts(array $filters): array
    {
        $counts = DB::query()
            ->fromSub(self::query($filters, withMode: false)->reorder(), 'rows')
            ->selectRaw('mode, COUNT(*) as aggregate')
            ->groupBy('mode')
            ->pluck('aggregate', 'mode')
            ->map(fn ($count) => (int) $count)
            ->all();

        return ['all' => array_sum($counts), ...$counts];
    }

    /**
     * Per-training counts, grouped in the database.
     */
    private static function counts(?int $office)
    {
        return self::withCountColumns(
            DB::table('registrations as r')
                ->join('trainings as t', 't.id', '=', 'r.training_id')
                ->when($office !== null, fn ($query) => $query
                    ->join('profiles as pr', 'pr.user_id', '=', 'r.user_id')
                    ->where('pr.field_office_id', $office))
                ->groupBy('r.training_id')
                ->select('r.training_id')
        );
    }

    /**
     * One training, every field office: the other way round.
     *
     * Pick a training and see each office's people on it, with the same
     * columns — which office filled the run and which still owes. Every
     * active office is listed, a zero row included, because "nobody from
     * Samar" is an answer HRD is looking for, not an absence. Participants
     * whose profile names no office get a row of their own at the end, so
     * the rows always add up to the training's total.
     *
     * A scoped user's office is passed as `$office` and is the only row.
     *
     * @return array{rows: list<array{id: int|null, name: string, counts: array<string, int>}>, totals: array<string, int>}
     */
    public static function byOffice(Training $training, ?int $office): array
    {
        $grouped = self::withCountColumns(
            DB::table('registrations as r')
                ->join('trainings as t', 't.id', '=', 'r.training_id')
                ->leftJoin('profiles as pr', 'pr.user_id', '=', 'r.user_id')
                ->where('r.training_id', $training->getKey())
                ->when($office !== null, fn ($query) => $query->where('pr.field_office_id', $office))
                ->groupBy('pr.field_office_id')
                ->select('pr.field_office_id')
        )->get()->keyBy(fn ($row) => $row->field_office_id ?? 'none');

        $columns = array_keys(self::COLUMNS);
        $countsOf = fn ($row) => array_combine(
            $columns,
            array_map(fn (string $column) => (int) ($row->{$column} ?? 0), $columns),
        );

        $offices = FieldOffice::query()
            ->when($office !== null, fn ($query) => $query->whereKey($office), fn ($query) => $query->active())
            ->orderBy('name')
            ->get(['id', 'name']);

        $rows = $offices->map(fn (FieldOffice $fieldOffice) => [
            'id' => $fieldOffice->id,
            'name' => $fieldOffice->name,
            'counts' => $countsOf($grouped->get($fieldOffice->id)),
        ])->values()->all();

        // Offices since deactivated, and people filed under none, still count.
        foreach ($grouped as $key => $row) {
            if ($key !== 'none' && $offices->contains('id', $key)) {
                continue;
            }

            $rows[] = [
                'id' => $key === 'none' ? null : (int) $key,
                'name' => $key === 'none' ? 'No field office on profile' : (FieldOffice::find($key)->name ?? 'Unknown office'),
                'counts' => $countsOf($row),
            ];
        }

        $totals = array_fill_keys($columns, 0);
        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $totals[$column] += $row['counts'][$column];
            }
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    /**
     * The count columns, added to a registrations query aliased `r` joined to
     * its training as `t`. One definition for both directions of the table.
     */
    private static function withCountColumns($query)
    {
        $slot = "r.status IN ('".implode("','", array_map(
            fn (RegistrationStatus $status) => $status->value,
            RegistrationStatus::occupying(),
        ))."')";

        $verified = PaymentStatus::Verified->value;
        $pending = PaymentStatus::Pending->value;
        $note = PaymentMethod::Promissory->value;

        $cleared = "EXISTS (SELECT 1 FROM payments pc WHERE pc.registration_id = r.id AND pc.status = '{$verified}' AND pc.payment_method <> '{$note}')";
        $waiting = "EXISTS (SELECT 1 FROM payments pw WHERE pw.registration_id = r.id AND pw.status = '{$pending}')";
        $noted = "EXISTS (SELECT 1 FROM payments pn WHERE pn.registration_id = r.id AND pn.status = '{$verified}' AND pn.payment_method = '{$note}')";
        $fee = 't.payment_required = 1 AND r.fee_waived = 0';

        return $query
            ->selectRaw("SUM(CASE WHEN {$slot} THEN 1 ELSE 0 END) as total")
            ->selectRaw("SUM(CASE WHEN {$slot} AND {$fee} AND {$cleared} THEN 1 ELSE 0 END) as paid")
            ->selectRaw("SUM(CASE WHEN {$slot} AND {$fee} AND NOT {$cleared} AND {$waiting} THEN 1 ELSE 0 END) as for_verification")
            ->selectRaw("SUM(CASE WHEN {$slot} AND {$fee} AND NOT {$cleared} AND NOT {$waiting} AND {$noted} THEN 1 ELSE 0 END) as promissory")
            ->selectRaw("SUM(CASE WHEN {$slot} AND {$fee} AND NOT {$cleared} AND NOT {$waiting} AND NOT {$noted} THEN 1 ELSE 0 END) as unpaid")
            ->selectRaw("SUM(CASE WHEN {$slot} AND NOT ({$fee}) THEN 1 ELSE 0 END) as free")
            ->selectRaw('SUM(CASE WHEN r.status = ? THEN 1 ELSE 0 END) as waitlisted', [RegistrationStatus::Waitlisted->value])
            ->selectRaw('SUM(CASE WHEN r.status = ? THEN 1 ELSE 0 END) as cancelled', [RegistrationStatus::Cancelled->value]);
    }
}
