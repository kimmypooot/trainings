<?php

namespace App\Http\Controllers\Admin;

use App\Enums\TrainingMode;
use App\Enums\TrainingStatus;
use App\Http\Controllers\Controller;
use App\Models\FieldOffice;
use App\Models\Training;
use App\Support\TrainingBreakdown;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Field Office Breakdown — OTRS's `fo-breakdown.php`, reached from the
 * button on Manage Trainings. See TrainingBreakdown for what is counted.
 *
 * Two directions of one table. With no training picked: one row per
 * training, counting one office's people (or everyone's). With a training
 * picked: that training, one row per field office.
 *
 * Open to every staff role, like the trainings list it sits behind: reading
 * the counts is a lookup. A Field Office sees only its own people and cannot
 * pick another office — the filter is forced in TrainingBreakdown::filtersFrom.
 */
class TrainingBreakdownController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = TrainingBreakdown::filtersFrom($request);
        $scoped = $request->user()->scopedFieldOfficeId() !== null;

        // Only a training that was ever offered can be picked; anything else
        // quietly falls back to the list rather than 404ing a stale link.
        $training = $filters['training']
            ? Training::whereKey($filters['training'])->where('status', '!=', TrainingStatus::Draft)->first()
            : null;

        $officeName = $filters['office'] !== null
            ? (FieldOffice::find($filters['office'])->name ?? 'Your office')
            : null;

        $columns = collect(TrainingBreakdown::COLUMNS)
            ->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])
            ->values()
            ->all();

        $shared = [
            'columns' => $columns,
            'modes' => array_map(
                fn (TrainingMode $mode) => ['value' => $mode->value, 'label' => $mode->label()],
                TrainingMode::cases(),
            ),
            'offices' => $scoped
                ? []
                : FieldOffice::active()->orderBy('name')->get(['id', 'name'])
                    ->map(fn (FieldOffice $office) => ['value' => $office->id, 'label' => $office->name])
                    ->all(),
            // The picker: every training that was ever offered, newest first.
            'trainingOptions' => Training::query()
                ->where('status', '!=', TrainingStatus::Draft)
                ->orderByDesc('starts_at')
                ->get(['id', 'title', 'starts_at'])
                ->map(fn (Training $option) => [
                    'value' => $option->id,
                    'label' => $option->title.' — '.$option->starts_at->format('d M Y'),
                ])
                ->all(),
            'scopeLabel' => $officeName ?? 'All field offices',
            'scoped' => $scoped,
            'filters' => [
                'search' => $filters['search'],
                'mode' => $filters['mode'],
                'office' => $scoped ? null : $filters['office'],
                'training' => $training?->id,
            ],
        ];

        if ($training) {
            $byOffice = TrainingBreakdown::byOffice($training, $request->user()->scopedFieldOfficeId());

            return Inertia::render('Admin/Trainings/Breakdown', [
                ...$shared,
                'training' => [
                    'id' => $training->id,
                    'title' => $training->title,
                    'starts_at' => $training->starts_at->format('d M Y'),
                    'ends_at' => $training->ends_at->format('d M Y'),
                    'venue' => $training->venue,
                    'mode' => $training->mode->label(),
                    'capacity' => $training->capacity,
                    'payment_required' => $training->payment_required,
                    'roster_url' => route('admin.trainings.roster', $training),
                ],
                'officeRows' => $byOffice['rows'],
                'totals' => $byOffice['totals'],
                'rows' => null,
                'modeCounts' => [],
            ]);
        }

        $rows = TrainingBreakdown::query($filters)
            ->paginate(TrainingBreakdown::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Admin/Trainings/Breakdown', [
            ...$shared,
            'training' => null,
            'officeRows' => [],
            'rows' => $rows->through(fn (Training $row) => [
                'id' => $row->id,
                'title' => $row->title,
                'starts_at' => $row->starts_at->format('d M Y'),
                'ends_at' => $row->ends_at->format('d M Y'),
                'venue' => $row->venue,
                'mode' => $row->mode->label(),
                'capacity' => $row->capacity,
                'payment_required' => $row->payment_required,
                'counts' => collect(array_keys(TrainingBreakdown::COLUMNS))
                    ->mapWithKeys(fn (string $column) => [$column => (int) $row->getAttribute($column)])
                    ->all(),
                'roster_url' => route('admin.trainings.roster', $row),
            ]),
            'totals' => TrainingBreakdown::totals($filters),
            'modeCounts' => TrainingBreakdown::modeCounts($filters),
        ]);
    }
}
