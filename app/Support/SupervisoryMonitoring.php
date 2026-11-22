<?php

namespace App\Support;

use App\Enums\RegistrationStatus;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Who has been through a Supervisory Development Course, and which runs.
 *
 * The SDC is the course the office is required to monitor: an agency
 * nominating someone for the next run wants to know whether they already sat
 * one, and HRD wants to know who in a province has had none. The answer
 * existed only as a per-training roster, so it meant opening every run one by
 * one and keeping the tally by hand.
 *
 * What counts as an SDC is `trainings.is_supervisory` — the explicit flag the
 * eligibility rule already keys off (see SupervisoryEligibility for why it is
 * a flag and not a title search). Other Leadership and Management runs are
 * deliberately left out: they are not monitored, and mixing them in would make
 * "has this person had an SDC?" harder to read, not easier.
 *
 * "Attended" means the participant was accounted for on at least one day
 * (`attended_at`, which AttendanceService keeps in step with the crediting
 * attendance rows) or the registration was closed out as completed. A
 * registration that was approved and never turned up is *not* attendance, and
 * a cancelled or rejected one never is, whatever its attendance rows say.
 *
 * The page and its export both read from here so that what is downloaded is
 * exactly the people on screen; ExportScopingTest's rule about field-office
 * scoping applies to both, and lives in base().
 */
class SupervisoryMonitoring
{
    /**
     * @return array{search: string, training: string, year: string, office: string}
     */
    public static function fromRequest(Request $request): array
    {
        $digits = fn (string $key) => ctype_digit($request->string($key)->toString()) ? $request->string($key)->toString() : '';

        return [
            'search' => trim($request->string('search')->toString()),
            'training' => $digits('training'),
            'year' => $digits('year'),
            // An office-scoped account cannot widen itself with this — base()
            // has already narrowed to its own office, and this only narrows
            // further — but the page does not offer it to them either.
            'office' => $digits('office'),
        ];
    }

    /** Registrations that count as having attended a Supervisory Development Course. */
    public static function attended(Builder $registrations): Builder
    {
        return $registrations
            ->whereIn('status', [RegistrationStatus::Approved, RegistrationStatus::Completed])
            ->where(fn (Builder $inner) => $inner
                ->whereNotNull('attended_at')
                ->orWhere('status', RegistrationStatus::Completed)
            )
            ->whereHas('training', fn (Builder $training) => $training->where('is_supervisory', true));
    }

    /**
     * Participants with at least one SDC attendance, inside the viewer's
     * office. Fails closed exactly as ParticipantFilter::base() does: an
     * office-scoped account with no office resolves to id 0 and sees nobody.
     *
     * @return Builder<User>
     */
    public static function base(?int $officeId): Builder
    {
        return User::query()
            ->whereHas('registrations', fn (Builder $registrations) => self::attended($registrations))
            ->when($officeId !== null, fn (Builder $query) => $query->whereHas(
                'profile',
                fn (Builder $profile) => $profile->where('field_office_id', $officeId)
            ));
    }

    /**
     * Narrow base() by the page's filters.
     *
     * The training and year filters decide *who appears* — someone who sat a
     * 2024 run appears under "2024" — but each row still shows that person's
     * whole SDC history (see withHistory()), because "Track 1 in 2024, and
     * Track 2 this year" is the question being asked.
     *
     * @param  array{search: string, training: string, year: string, office: string}  $filters
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public static function apply(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('name', 'like', "%{$filters['search']}%")
                ->orWhere('email', 'like', "%{$filters['search']}%")
                ->orWhereHas('profile', fn (Builder $profile) => $profile
                    ->where('organization_name', 'like', "%{$filters['search']}%")
                    ->orWhere('position_title', 'like', "%{$filters['search']}%")
                )
            ))
            ->when($filters['office'] !== '', fn (Builder $query) => $query->whereHas(
                'profile',
                fn (Builder $profile) => $profile->where('field_office_id', (int) $filters['office'])
            ))
            ->when($filters['training'] !== '' || $filters['year'] !== '', fn (Builder $query) => $query->whereHas(
                'registrations',
                fn (Builder $registrations) => self::attended($registrations)
                    ->when($filters['training'] !== '', fn (Builder $inner) => $inner->where('training_id', (int) $filters['training']))
                    ->when($filters['year'] !== '', fn (Builder $inner) => $inner->whereHas(
                        'training',
                        fn (Builder $training) => $training->whereYear('starts_at', (int) $filters['year'])
                    ))
            ));
    }

    /**
     * Eager-load each participant's SDC history.
     *
     * Ordered in history() rather than here: ordering an eager load by a
     * column of another table needs a join, and a join puts `trainings.status`
     * beside `registrations.status` in one query.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public static function withHistory(Builder $query): Builder
    {
        return $query->with([
            'profile.fieldOffice',
            'registrations' => fn ($registrations) => self::attended($registrations->getQuery())->with(['training', 'certificate']),
        ]);
    }

    /**
     * The participant's SDC registrations as loaded by withHistory(), oldest
     * run first — the order a career reads in. The id breaks a tie between two
     * runs starting the same day, so the order is total.
     *
     * @return Collection<int, Registration>
     */
    public static function history(User $user): Collection
    {
        return $user->registrations
            ->sortBy([
                fn (Registration $a, Registration $b) => $a->training->starts_at <=> $b->training->starts_at,
                fn (Registration $a, Registration $b) => $a->id <=> $b->id,
            ])
            ->values();
    }

    /**
     * The number of the certificate this attendance earned, once released.
     * A row with no `generated_at` is a half-finished release, which the
     * certificate register does not show either.
     */
    public static function certificateNumber(Registration $registration): ?string
    {
        $certificate = $registration->certificate;

        return $certificate?->getAttribute('generated_at') ? $certificate->getAttribute('certificate_number') : null;
    }
}
