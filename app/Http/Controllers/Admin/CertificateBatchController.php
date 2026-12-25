<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CertificateType;
use App\Enums\Curriculum;
use App\Enums\TrainingMode;
use App\Http\Controllers\Controller;
use App\Models\CertificateBatch;
use App\Support\CertificateService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Certificates for a list of names: an agency-requested training, or an
 * activity whose participants never registered here. OTRS's
 * `agency_certificates.php` and `appearance_certificates.php`, on one screen.
 */
class CertificateBatchController extends Controller
{
    public const MAX_NAMES = 200;

    public function index(): Response
    {
        $batches = CertificateBatch::with('creator')
            ->withCount([
                'certificates',
                'certificates as waiting_count' => fn ($query) => $query->whereNull('generated_at'),
            ])
            ->latest('id')
            ->paginate(20);

        return Inertia::render('Admin/Certificates/Batches', [
            'batches' => $batches->through(fn (CertificateBatch $batch) => [
                'id' => $batch->id,
                'title' => $batch->title,
                'type' => $batch->type->label(),
                'venue' => $batch->venue,
                'dates' => CertificateService::displayDateRange($batch->starts_at, $batch->ends_at),
                'certificates' => (int) $batch->getAttribute('certificates_count'),
                'waiting' => (int) $batch->getAttribute('waiting_count'),
                'issued_by' => $batch->creator?->name,
                'issued_at' => $batch->created_at?->format('d M Y'),
                'register_url' => route('admin.certificates.index', ['batch' => $batch->id]),
                'zip_url' => route('admin.certificates.zip', ['batch' => $batch->id]),
            ]),
            'types' => array_map(
                fn (CertificateType $type) => [
                    'value' => $type->value,
                    'label' => $type->label(),
                    'faceToFaceOnly' => ! $type->allowedFor(TrainingMode::Online),
                ],
                CertificateType::cases(),
            ),
            'modes' => TrainingMode::options(),
            'curricula' => Curriculum::options(),
            'maxNames' => self::MAX_NAMES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::enum(CertificateType::class), function (string $attribute, mixed $value, Closure $fail) use ($request) {
                $mode = TrainingMode::tryFrom($request->string('mode')->toString());

                if ($mode !== null && CertificateType::tryFrom((string) $value)?->allowedFor($mode) === false) {
                    $fail('The combined certificates are for face-to-face trainings only.');
                }
            }],
            'title' => ['required', 'string', 'max:255'],
            'category' => ['nullable', Rule::enum(Curriculum::class)],
            'venue' => ['required', 'string', 'max:255'],
            'mode' => ['required', Rule::enum(TrainingMode::class)],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after_or_equal:starts_at'],
            'training_hours' => ['nullable', 'integer', 'min:1', 'max:999'],
            'signatory_name' => ['nullable', 'string', 'max:128'],
            'names' => ['required', 'string', 'max:100000'],
        ]);

        $people = $this->people($validated['names']);

        if ($people === [] || count($people) > self::MAX_NAMES) {
            return back()->withErrors(['names' => $people === []
                ? 'List at least one name.'
                : 'List up to '.self::MAX_NAMES.' names at a time. This list has '.count($people).'.']);
        }

        foreach ($people as $index => $person) {
            if ($person['name'] === '' || max(array_map(fn (?string $part) => mb_strlen((string) $part), $person)) > 255) {
                return back()->withErrors(['names' => 'Line '.($index + 1).' has no name, or is too long.']);
            }
        }

        unset($validated['names']);
        CertificateService::issueBatch($validated, $people, $request->user());

        return back()->with('success', count($people).' certificate(s) issued. The PDFs are being prepared.');
    }

    /** Draw whatever a failed job left without a PDF. */
    public function retry(CertificateBatch $certificateBatch): RedirectResponse
    {
        $count = CertificateService::renderBatch($certificateBatch);

        return back()->with('success', $count === 0 ? 'Every PDF is ready.' : "Preparing {$count} PDF(s).");
    }

    /**
     * One person per line: name, position, agency, split by tabs (as pasted
     * from a spreadsheet) or by a vertical bar.
     *
     * @return list<array{name: string, position: string|null, agency: string|null}>
     */
    private function people(string $names): array
    {
        $people = [];

        foreach (preg_split('/\R/u', $names) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            $parts = array_map(trim(...), preg_split('/[\t|]/', $line) ?: []);

            $people[] = [
                'name' => $parts[0] ?? '',
                'position' => ($parts[1] ?? '') ?: null,
                'agency' => ($parts[2] ?? '') ?: null,
            ];
        }

        return $people;
    }
}
