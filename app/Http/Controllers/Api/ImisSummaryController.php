<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Enums\TrainingStatus;
use App\Http\Controllers\Controller;
use App\Models\AgencyRequest;
use App\Models\Certificate;
use App\Models\Payment;
use App\Models\Registration;
use App\Models\Training;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * TRAINS's summary for the IMIS Executive Dashboard: totals only, in the IMIS
 * summary feed format (version 1, new-imis docs/executive-feed.md). IMIS
 * calls it every 30 minutes with the key generated in IMIS as a bearer token
 * (IMIS_FEED_KEY). No participant is ever named (RA 10173); breakdowns are
 * by field office or status. The figures are starters until management
 * agrees which ones to track.
 */
class ImisSummaryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $key = (string) config('services.imis.feed_key');
        abort_if($key === '', 404);
        abort_unless(hash_equals($key, (string) $request->bearerToken()), 401);

        $now = now();
        $scheduled = Training::query()->where('status', TrainingStatus::Published)->notEnded();
        $next = (clone $scheduled)->orderBy('starts_at')->first(['title', 'starts_at']);
        $registrationsThisMonth = Registration::query()
            ->whereYear('registrations.created_at', $now->year)
            ->whereMonth('registrations.created_at', $now->month);
        $byStatus = (clone $registrationsThisMonth)
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $verifiedThisMonth = Payment::query()->where('status', PaymentStatus::Verified)
            ->whereYear('verified_at', $now->year)->whereMonth('verified_at', $now->month);

        return response()->json([
            'version' => 1,
            'generated_at' => $now->toIso8601String(),
            'metrics' => [
                [
                    'key' => 'trainings.scheduled',
                    'label' => 'Trainings scheduled or under way',
                    'value' => (clone $scheduled)->count(),
                    'unit' => 'count',
                    'note' => $next ? "Next: {$next->title}, {$next->starts_at->format('M j, Y')}" : null,
                ],
                [
                    'key' => 'registrations.month',
                    'label' => 'Registrations received this month',
                    'value' => (int) $byStatus->sum(),
                    'unit' => 'count',
                    'period' => $now->format('F Y'),
                    'breakdown' => array_map(fn (RegistrationStatus $status) => [
                        'label' => $status->label(),
                        'value' => (int) ($byStatus[$status->value] ?? 0),
                    ], RegistrationStatus::cases()),
                ],
                [
                    'key' => 'participants.month_by_office',
                    'label' => 'Participants registered this month, by field office',
                    'value' => (clone $registrationsThisMonth)->distinct()->count('registrations.user_id'),
                    'unit' => 'count',
                    'period' => $now->format('F Y'),
                    'breakdown' => (clone $registrationsThisMonth)
                        ->leftJoin('profiles', 'profiles.user_id', '=', 'registrations.user_id')
                        ->leftJoin('field_offices', 'field_offices.id', '=', 'profiles.field_office_id')
                        ->selectRaw('field_offices.name as office, COUNT(DISTINCT registrations.user_id) as total')
                        ->groupBy('field_offices.name')
                        ->orderByDesc('total')
                        ->limit(50)
                        ->toBase()
                        ->get()
                        ->map(fn ($row) => ['label' => $row->office ?? 'No field office', 'value' => (int) $row->total])
                        ->all(),
                ],
                [
                    'key' => 'certificates.issued_year',
                    'label' => 'Certificates issued this year',
                    'value' => Certificate::query()->whereYear('generated_at', $now->year)->count(),
                    'unit' => 'count',
                    'period' => (string) $now->year,
                ],
                [
                    'key' => 'payments.pending',
                    'label' => 'Payments awaiting verification',
                    'value' => Payment::query()->pending()->count(),
                    'unit' => 'count',
                ],
                [
                    'key' => 'payments.verified_month',
                    'label' => 'Training fees verified this month',
                    'value' => (float) (clone $verifiedThisMonth)->sum('amount'),
                    'unit' => 'peso',
                    'period' => $now->format('F Y'),
                    'note' => (clone $verifiedThisMonth)->count().' payments',
                ],
                [
                    'key' => 'agency_requests.awaiting',
                    'label' => 'Agency training requests awaiting HRD',
                    'value' => AgencyRequest::query()->awaitingStaff()->count(),
                    'unit' => 'count',
                    'note' => AgencyRequest::query()->open()->count().' open in all',
                ],
            ],
        ]);
    }
}
