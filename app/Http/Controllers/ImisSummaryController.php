<?php

namespace App\Http\Controllers;

use App\Enums\AgencyRequestStatus;
use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Models\AgencyRequest;
use App\Models\Certificate;
use App\Models\FieldOffice;
use App\Models\Payment;
use App\Models\Registration;
use App\Models\Training;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * TIMS's summary for the IMIS Executive Dashboard: totals only, in the IMIS
 * summary feed format (version 1, ../new-imis docs/executive-feed.md). IMIS
 * calls it every 30 minutes with the key generated in IMIS as a bearer
 * token (IMIS_FEED_KEY). The figures are starters until management agrees
 * which ones to track.
 */
class ImisSummaryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $key = (string) config('services.imis.feed_key');
        abort_if($key === '', 404);
        abort_unless(hash_equals($key, (string) $request->bearerToken()), 401);

        $scheduled = Training::query()->visible()->notEnded();
        $nextTraining = (clone $scheduled)->orderBy('starts_at')->first();

        // Qualified: byFieldOffice() joins `profiles`, which also has a
        // `created_at` column, and an unqualified column is ambiguous once joined.
        $registeredThisMonth = Registration::query()
            ->whereYear('registrations.created_at', now()->year)
            ->whereMonth('registrations.created_at', now()->month);

        return response()->json([
            'version' => 1,
            'generated_at' => now()->toIso8601String(),
            'metrics' => [
                [
                    'key' => 'trainings.scheduled',
                    'label' => 'Published trainings scheduled or under way',
                    'value' => $scheduled->count(),
                    'unit' => 'count',
                    'note' => $nextTraining ? 'Next: '.$nextTraining->title.', '.$nextTraining->dateRange() : null,
                ],
                [
                    'key' => 'registrations.month',
                    'label' => 'Registrations received this month',
                    'value' => (clone $registeredThisMonth)->count(),
                    'unit' => 'count',
                    'period' => now()->format('F Y'),
                    'breakdown' => $this->byRegistrationStatus(clone $registeredThisMonth),
                ],
                [
                    'key' => 'participants.month_by_office',
                    'label' => 'Participants registered this month',
                    'value' => (clone $registeredThisMonth)->count(),
                    'unit' => 'count',
                    'period' => now()->format('F Y'),
                    'breakdown' => $this->byFieldOffice(clone $registeredThisMonth),
                ],
                [
                    'key' => 'certificates.issued_year',
                    'label' => 'Certificates issued this year',
                    'value' => Certificate::query()->whereYear('generated_at', now()->year)->count(),
                    'unit' => 'count',
                    'period' => (string) now()->year,
                ],
                [
                    'key' => 'payments.pending',
                    'label' => 'Payments awaiting verification',
                    'value' => Payment::query()->where('status', PaymentStatus::Pending)->count(),
                    'unit' => 'count',
                ],
                [
                    'key' => 'payments.verified_month',
                    'label' => 'Fees verified this month',
                    'value' => (float) Payment::query()
                        ->where('status', PaymentStatus::Verified)
                        ->whereYear('verified_at', now()->year)
                        ->whereMonth('verified_at', now()->month)
                        ->sum('amount'),
                    'unit' => 'peso',
                    'period' => now()->format('F Y'),
                ],
                [
                    'key' => 'agency_requests.awaiting',
                    'label' => 'Agency training requests awaiting HRD',
                    'value' => AgencyRequest::query()->whereIn('status', $this->awaitingStaffStatuses())->count(),
                    'unit' => 'count',
                ],
            ],
        ]);
    }

    /**
     * @param  Builder<Registration>  $query
     * @return list<array{label: string, value: int}>
     */
    private function byRegistrationStatus($query): array
    {
        // `toBase()`: a plain query, not Eloquent-cast, so pluck's keys are
        // the raw column values IMIS can safely count by.
        $totals = $query->toBase()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return array_map(fn (RegistrationStatus $status) => [
            'label' => $status->label(),
            'value' => (int) ($totals[$status->value] ?? 0),
        ], RegistrationStatus::cases());
    }

    /**
     * Grouped by the participant's own office (`profiles.field_office_id`),
     * not the office of whoever signed them up.
     *
     * @param  Builder<Registration>  $query
     * @return list<array{label: string, value: int}>
     */
    private function byFieldOffice($query): array
    {
        $totals = $query->toBase()
            ->join('profiles', 'profiles.user_id', '=', 'registrations.user_id')
            ->selectRaw('profiles.field_office_id, COUNT(*) as total')
            ->groupBy('profiles.field_office_id')
            ->pluck('total', 'field_office_id');

        return FieldOffice::query()->orderBy('name')->get(['id', 'name'])
            ->map(fn (FieldOffice $office) => [
                'label' => $office->name,
                'value' => (int) ($totals[$office->id] ?? 0),
            ])->all();
    }

    /**
     * @return list<string>
     */
    private function awaitingStaffStatuses(): array
    {
        return array_values(array_map(
            fn (AgencyRequestStatus $status) => $status->value,
            array_filter(AgencyRequestStatus::cases(), fn (AgencyRequestStatus $status) => $status->awaitsStaff()),
        ));
    }
}
