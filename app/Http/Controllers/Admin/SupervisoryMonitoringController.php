<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FieldOffice;
use App\Models\Registration;
use App\Models\Training;
use App\Models\User;
use App\Support\SupervisoryMonitoring;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Supervisory Development Course monitoring register: one row per person
 * who has attended an SDC, with every run they attended. What counts, and
 * why, is SupervisoryMonitoring's.
 *
 * Read-open to every staff role, scoped by office, on the same reasoning as
 * the certificate register — it is a lookup, and it changes nothing.
 */
class SupervisoryMonitoringController extends Controller
{
    public function index(Request $request): Response
    {
        $officeId = $request->user()->scopedFieldOfficeId();
        $filters = SupervisoryMonitoring::fromRequest($request);

        $participants = SupervisoryMonitoring::withHistory(
            SupervisoryMonitoring::apply(SupervisoryMonitoring::base($officeId), $filters)
        )
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('Admin/Supervisory/Index', [
            'participants' => $participants->through(fn (User $user) => $this->row($user)),
            'filters' => $filters,
            'stats' => $this->stats($officeId),
            'trainings' => $this->trainingOptions($officeId),
            'years' => $this->yearOptions($officeId),
            // An office-scoped account already sees one office; offering it a
            // list of the others would be a control that can only empty the page.
            // Values as strings, matching what the query string hands back.
            'offices' => $officeId === null
                ? array_map(fn (array $office) => ['value' => (string) $office['value'], 'label' => $office['label']], FieldOffice::options())
                : [],
            'scopedTo' => $request->user()->workingFieldOffice()?->name,
            'exportUrl' => route(
                'admin.exports.supervisory',
                array_filter($filters, fn (string $value) => $value !== ''),
            ),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(User $user): array
    {
        $history = SupervisoryMonitoring::history($user);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'position' => $user->profile?->position_title,
            'salary_grade' => $user->profile?->salary_grade,
            'agency' => $user->profile?->organization_name,
            'field_office' => $user->profile?->fieldOffice?->name,
            'trainings' => $history->map(fn (Registration $registration) => [
                'registration_id' => $registration->id,
                'training_id' => $registration->training_id,
                'title' => $registration->training->title,
                'starts_at' => $registration->training->starts_at->format('d M Y'),
                'ends_at' => $registration->training->ends_at?->format('d M Y'),
                'status' => $registration->status->value,
                'status_label' => $registration->status->label(),
                'certificate' => SupervisoryMonitoring::certificateNumber($registration),
            ])->all(),
        ];
    }

    /**
     * Counted over the whole register in this office, never the filtered
     * page — the tiles answer "how many people", and narrowing the list
     * should not make that read smaller.
     *
     * @return array<string, int>
     */
    private function stats(?int $officeId): array
    {
        $thisYear = fn (Builder $query) => $query->whereHas(
            'training',
            fn (Builder $training) => $training->whereYear('starts_at', now()->year)
        );

        return [
            'participants' => SupervisoryMonitoring::base($officeId)->count(),
            'attendances' => $this->attendances($officeId)->count(),
            'this_year' => $thisYear($this->attendances($officeId))->count(),
            'runs' => $this->attendances($officeId)->distinct()->count('training_id'),
        ];
    }

    /** SDC attendances by participants of this office. */
    private function attendances(?int $officeId): Builder
    {
        return SupervisoryMonitoring::attended(Registration::query())
            ->when($officeId !== null, fn (Builder $query) => $query->whereHas(
                'user.profile',
                fn (Builder $profile) => $profile->where('field_office_id', $officeId)
            ));
    }

    /**
     * Only runs somebody in this office actually attended, so the filter never
     * offers an option that empties the list.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function trainingOptions(?int $officeId): array
    {
        return Training::whereIn('id', $this->attendances($officeId)->select('training_id'))
            ->orderByDesc('starts_at')
            ->get()
            ->map(fn (Training $training) => [
                'value' => (string) $training->id,
                'label' => $training->title.' — '.$training->starts_at->format('M Y'),
            ])
            ->all();
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function yearOptions(?int $officeId): array
    {
        return Training::whereIn('id', $this->attendances($officeId)->select('training_id'))
            ->selectRaw('YEAR(starts_at) as year')
            ->distinct()
            ->orderByDesc('year')
            ->pluck('year')
            ->map(fn ($year) => ['value' => (string) $year, 'label' => (string) $year])
            ->all();
    }
}
