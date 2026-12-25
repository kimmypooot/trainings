<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CertificateType;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Jobs\ReleaseCertificates;
use App\Models\Certificate;
use App\Models\CertificateBatch;
use App\Models\CertificateVerification;
use App\Models\Registration;
use App\Models\Training;
use App\Notifications\CertificateReleased;
use App\Support\ActivityLogger;
use App\Support\CertificateService;
use App\Support\CertificateSignatory;
use App\Support\Exports\SpreadsheetExport;
use App\Support\QrCodeBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * HRD's side of certificate issuance, ported from v1's
 * `admin/hrd/certificates.php`.
 */
class CertificateController extends Controller
{
    /** One field-office run fits comfortably; the whole register does not. */
    private const ZIP_LIMIT = 300;

    /** Also the most a bulk action takes: a selection is the page in front of the officer. */
    private const PER_PAGE = 25;

    /**
     * Every certificate issued, ported from v1's `certificates.php`.
     *
     * v1 made you pick a training before it would show you anything, which is
     * the wrong way round for the question the office actually gets asked —
     * someone rings up quoting a certificate number, or a name, and nobody
     * knows which run it came from. So this is a flat directory with the
     * training as a filter rather than a prerequisite.
     */
    public function index(Request $request): Response
    {
        $filters = [
            'search' => $request->string('search')->toString(),
            'training' => $request->string('training')->toString(),
            'batch' => $request->string('batch')->toString(),
            'type' => $request->string('type')->toString(),
            'emailed' => $request->string('emailed')->toString(),
            'year' => $request->string('year')->toString(),
        ];

        $officeId = $request->user()->scopedFieldOfficeId();

        $certificates = Certificate::register($filters, $officeId)
            ->with(['user', 'training', 'batch'])
            ->latest('generated_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);
        $certificates->withQueryString();

        return Inertia::render('Admin/Certificates/Index', [
            'certificates' => $certificates->through(fn (Certificate $certificate) => [
                'id' => $certificate->id,
                'number' => $certificate->certificate_number,
                'type' => $certificate->type->label(),
                'participant' => $certificate->holderName(),
                'email' => $certificate->user?->email,
                'training' => $certificate->source()->title,
                'issued_at' => $certificate->generated_at?->format('d M Y'),
                'email_sent_at' => $certificate->email_sent_at?->format('d M Y'),
                'verifications' => $certificate->verification_count,
                'downloads' => $certificate->download_count,
                'last_verified_at' => $certificate->last_verified_at?->diffForHumans(),
                'revoked' => $certificate->isRevoked(),
                // The public URL printed on the document, so staff can check
                // what a caller is looking at without leaving the page.
                'verify_url' => $certificate->type->provesCompletion() ? $certificate->verificationUrl() : null,
                'download_url' => route('admin.certificates.download', $certificate),
                'view_url' => route('admin.certificates.view', $certificate),
            ]),
            'filters' => $filters,
            'types' => CertificateType::options(),
            // Named, so a register narrowed to one batch says so.
            'batchTitle' => $filters['batch'] !== '' && $officeId === null
                ? CertificateBatch::whereKey($filters['batch'])->value('title')
                : null,
            'stats' => $this->stats($officeId),
            'trainings' => $this->issuingTrainings($officeId),
            // The years that have actually issued something, so the filter never
            // offers an empty one.
            'years' => $this->scoped($officeId)
                ->selectRaw('YEAR(generated_at) as year')
                ->distinct()
                ->orderByDesc('year')
                ->pluck('year')
                ->map(fn ($year) => ['value' => (string) $year, 'label' => (string) $year])
                ->all(),
            // Regenerate carries the same permission as resend — both correct
            // an already-issued document rather than issuing a new one — so
            // one gate serves both rather than a second copy of the same role
            // list drifting from it.
            'can' => [
                'resend' => $this->mayResend($request),
                'regenerate' => $this->mayResend($request),
                'issueBatches' => $request->user()->role->managesTrainings(),
            ],
            'scopedTo' => $request->user()->workingFieldOffice()?->name,
            // The export honours the same filters the register is showing, and
            // the field-office scope, so what staff download is what they see.
            //
            // Empty-string rather than falsy: the "Not yet emailed" option's
            // value is "0", which a bare array_filter drops — so filtering the
            // register to un-emailed certificates and pressing Export handed
            // back every certificate instead, which is the one case where a
            // silently wider download actually matters.
            'exportUrl' => route(
                'admin.exports.certificates',
                array_filter($filters, fn (string $value) => $value !== ''),
            ),
            'zipUrl' => route('admin.certificates.zip', array_filter($filters, fn (string $value) => $value !== '')),
        ]);
    }

    /**
     * The PDFs the register is showing, in one ZIP, for printing or sending on
     * as a set. Same filters and office scope as the list. A revoked
     * certificate is left out: this must not put one back in circulation.
     *
     * `ids` narrows it to the rows ticked on the screen.
     */
    public function zip(Request $request): BinaryFileResponse|RedirectResponse
    {
        $filters = $request->only(['search', 'training', 'batch', 'type', 'emailed', 'year']);
        $ids = $request->validate([
            'ids' => ['sometimes', 'array', 'max:'.self::ZIP_LIMIT],
            'ids.*' => ['integer'],
        ])['ids'] ?? null;

        $certificates = Certificate::register($filters, $request->user()->scopedFieldOfficeId())
            ->when($ids !== null, fn ($query) => $query->whereKey($ids))
            ->whereNull('revoked_at')
            ->with(['user', 'batch'])
            ->orderBy('id')
            ->limit(self::ZIP_LIMIT + 1)
            ->get();

        if ($certificates->count() > self::ZIP_LIMIT) {
            return back()->withErrors(['certificate' => 'A ZIP holds up to '.self::ZIP_LIMIT.' certificates. Narrow the list first, for example to one training.']);
        }

        $disk = Storage::disk(CertificateService::DISK);
        $path = (string) tempnam(sys_get_temp_dir(), 'certificates');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);

        foreach ($certificates as $certificate) {
            if ($disk->exists($certificate->file_path)) {
                // The id keeps two people of one name apart when there is no number.
                $name = $certificate->certificate_number ?? "Appearance-{$certificate->id}";
                $zip->addFromString(
                    Str::ascii(preg_replace('/[^\pL\pN .,-]+/u', '', "{$name} {$certificate->holderName()}")).'.pdf',
                    (string) $disk->get($certificate->file_path),
                );
            }
        }

        $files = $zip->count();
        $zip->close();

        if ($files === 0) {
            @unlink($path);

            return back()->withErrors(['certificate' => 'There are no certificate files to download for this list.']);
        }

        ActivityLogger::record('export.downloaded', null, "Downloaded {$files} certificate PDF(s) as a ZIP.", [
            'export' => 'certificate PDFs',
            'filters' => array_filter([...$filters, 'ids' => $ids], fn ($value) => $value !== null && $value !== ''),
            'format' => 'zip',
            'scoped_to_field_office_id' => $request->user()->scopedFieldOfficeId(),
        ], $request->user());

        $response = response()->download($path, 'csc-trains-certificates.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend();
        // What ends the button's waiting state; see useDownload.
        $response->headers->setCookie(SpreadsheetExport::handshakeCookie());

        return $response;
    }

    /**
     * One certificate, with the record of who has looked it up — v1's
     * `qrcodes.php` and its verification-history dialog.
     *
     * The counts on the register answer "has anyone checked this?"; this
     * answers the question that follows, which is the one that matters when an
     * employer disputes a document: who checked, from where, and when. The data
     * has been written since release (CertificateService::recordVerification)
     * with nothing reading it back until now.
     */
    public function show(Request $request, Certificate $certificate): Response
    {
        $this->authorizeCertificate($request, $certificate);

        $certificate->load(['user', 'training', 'batch']);
        $public = $certificate->type->provesCompletion();
        $editable = $this->mayResend($request) && ! $certificate->isRevoked();

        return Inertia::render('Admin/Certificates/Show', [
            'certificate' => [
                'id' => $certificate->id,
                'number' => $certificate->certificate_number,
                'type' => $certificate->type->label(),
                'participant' => $certificate->holderName(),
                'email' => $certificate->user?->email,
                'training' => $certificate->source()->title,
                'issued_at' => $certificate->generated_at?->format('d M Y, g:i A'),
                'email_sent_at' => $certificate->email_sent_at?->format('d M Y, g:i A'),
                'verifications' => $certificate->verification_count,
                'downloads' => $certificate->download_count,
                'last_verified_at' => $certificate->last_verified_at?->format('d M Y, g:i A'),
                'last_downloaded_at' => $certificate->last_downloaded_at?->format('d M Y, g:i A'),
                'verify_url' => $public ? $certificate->verificationUrl() : null,
                'download_url' => route('admin.certificates.download', $certificate),
                'view_url' => route('admin.certificates.view', $certificate),
                // The same code printed on the document. Rendered server-side
                // as a data URI so the page stays self-contained — no request
                // to an external QR service with a certificate code in the URL.
                'qr' => $public ? QrCodeBuilder::dataUri($certificate->verificationUrl(), size: 320) : null,
                'is_released' => $certificate->isReleased(),
                'revoked' => $certificate->isRevoked() ? [
                    'at' => $certificate->revoked_at?->format('d M Y, g:i A'),
                    'by' => $certificate->revoker?->name,
                    'reason' => $certificate->revocation_reason,
                ] : null,
            ],
            // Newest first, and capped: this is a "who has been asking lately"
            // panel, not an export. A certificate that has been checked
            // thousands of times should not drag the page down with it.
            'verifications' => $certificate->verifications()
                // Insertion order breaks the tie: `verified_at` has one-second
                // resolution, and a certificate doing the rounds at an agency
                // gets checked several times within the same second.
                ->orderByDesc('verified_at')
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->map(fn (CertificateVerification $hit) => [
                    'id' => $hit->id,
                    'verified_at' => $hit->verified_at?->format('d M Y, g:i A'),
                    'ip_address' => $hit->ip_address,
                    'user_agent' => $hit->user_agent,
                ])
                ->all(),
            // Regenerate carries the same permission as resend — both correct
            // an already-issued document rather than issuing a new one — so
            // one gate serves both rather than a second copy of the same role
            // list drifting from it.
            // A revoked certificate is neither re-sent nor regenerated — both
            // would put a withdrawn document back in somebody's hands. Revoking
            // is HRD's, like releasing: the routes say so.
            'can' => [
                // A batch certificate has no account to email.
                'resend' => $editable && $certificate->user !== null,
                'regenerate' => $editable,
                'revoke' => $request->user()->role->managesTrainings() && ! $certificate->isRevoked(),
            ],
        ]);
    }

    /**
     * Hand a staff member the issued PDF.
     *
     * The office gets asked to re-send or reprint constantly, and until now the
     * only copy staff could reach was the participant's own download.
     */
    public function download(Request $request, Certificate $certificate): StreamedResponse
    {
        $this->authorizeCertificate($request, $certificate);

        abort_unless($certificate->isReleased(), 404);

        // The record can outlive its file — seeded data carries a path with no
        // PDF behind it, and a purged storage directory does the same.
        abort_unless(Storage::disk(CertificateService::DISK)->exists($certificate->file_path), 404);

        return Storage::disk(CertificateService::DISK)->download(
            $certificate->file_path,
            "{$certificate->reference()}.pdf"
        );
    }

    /**
     * The same PDF as `download()`, but inline — a staff member confirming
     * what a caller is looking at wants it opened beside this page, not saved
     * to disk and reopened from downloads. Same authorization, same file.
     */
    public function view(Request $request, Certificate $certificate): StreamedResponse
    {
        $this->authorizeCertificate($request, $certificate);

        abort_unless($certificate->isReleased(), 404);

        abort_unless(Storage::disk(CertificateService::DISK)->exists($certificate->file_path), 404);

        return Storage::disk(CertificateService::DISK)->download(
            $certificate->file_path,
            null,
            ['Content-Disposition' => "inline; filename=\"{$certificate->reference()}.pdf\""],
        );
    }

    /**
     * Send the certificate email again, ported from v1's
     * `send-certificate-email.php`.
     *
     * The commonest reason is the plainest: the first one went to a mailbox the
     * participant no longer reads, or was never delivered at all. Nothing is
     * re-issued — the same stored PDF is linked, so the document in circulation
     * does not change.
     */
    public function resend(Request $request, Certificate $certificate): RedirectResponse
    {
        $this->authorizeCertificate($request, $certificate);

        abort_unless($certificate->isReleased() && ! $certificate->isRevoked() && $certificate->user !== null, 404);

        $this->email($certificate);

        return back()->with(
            'success',
            "{$certificate->reference()} re-sent to {$certificate->user->email}."
        );
    }

    /**
     * Re-render the stored PDF from the certificate's current data — the same
     * number and verification code, a fresh file. For a name corrected on the
     * profile after release, or a template fix that should reach a document
     * already issued. Never automatic: see CertificateService::regenerate().
     */
    public function regenerate(Request $request, Certificate $certificate): RedirectResponse
    {
        $this->authorizeCertificate($request, $certificate);

        abort_unless($certificate->isReleased(), 404);

        CertificateService::regenerate($certificate, $request->user());

        return back()->with(
            'success',
            "{$certificate->reference()} PDF regenerated."
        );
    }

    /**
     * Re-send or regenerate the certificates ticked on the register. The same
     * rules as one at a time; whatever they rule out is skipped and counted.
     */
    public function bulk(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['resend', 'regenerate'])],
            'ids' => ['required', 'array', 'max:'.self::PER_PAGE],
            'ids.*' => ['integer', 'distinct'],
        ]);
        $resending = $validated['action'] === 'resend';

        $certificates = $this->scoped($request->user()->scopedFieldOfficeId())
            ->whereKey($validated['ids'])
            ->whereNull('revoked_at')
            ->when($resending, fn ($query) => $query->whereNotNull('user_id'))
            // Nobody regenerates their own; the service refuses it as well.
            ->unless($resending, fn ($query) => $query->where(fn ($own) => $own
                ->whereNull('user_id')
                ->orWhere('user_id', '!=', $request->user()->getKey())))
            ->with(['user', 'training', 'batch'])
            ->orderBy('id')
            ->get();

        $done = 0;
        $stopped = null;

        foreach ($certificates as $certificate) {
            // A page of merged PDFs takes over 20 seconds, so the limit is per certificate.
            // Never where there is none: it would then cut off the rest of the process.
            if ((int) ini_get('max_execution_time') > 0) {
                set_time_limit(30);
            }

            try {
                $resending
                    ? $this->email($certificate)
                    : CertificateService::regenerate($certificate, $request->user());
                $done++;
            } catch (ValidationException $e) {
                // Stop at the first: it is nearly always the e-signature, and
                // an IMIS that is down would be waited on once per certificate.
                $stopped = "Stopped at {$certificate->reference()} ({$certificate->holderName()}): {$e->getMessage()}";
                break;
            }
        }

        $skipped = count($validated['ids']) - $certificates->count();
        $message = $done.' '.Str::plural('certificate', $done).($resending ? ' re-sent.' : ' regenerated.')
            .($skipped > 0 ? " {$skipped} skipped (".($resending
                ? 'revoked, or no participant account to email'
                : 'revoked, or your own certificate').').' : '');

        return $stopped === null && $done > 0
            ? back()->with('success', $message)
            : back()->withErrors(['certificate' => trim("{$message} {$stopped}")]);
    }

    private function email(Certificate $certificate): void
    {
        $certificate->user->notify(new CertificateReleased($certificate));
        $certificate->forceFill(['email_sent_at' => now()])->save();
    }

    /**
     * Withdraw an issued certificate — see CertificateService::revoke().
     * HRD's alone, like releasing one; the route group says so.
     */
    public function revoke(Request $request, Certificate $certificate): RedirectResponse
    {
        $this->authorizeCertificate($request, $certificate);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        CertificateService::revoke($certificate, $request->user(), $validated['reason']);

        return back()->with(
            'success',
            "{$certificate->reference()} revoked.".($certificate->type->provesCompletion()
                ? ' The verify page now reports it as no longer valid.'
                : '')
        );
    }

    /**
     * Certificates this staff member may see.
     *
     * Field-office staff are limited to their own office's participants, the
     * same invariant the roster and the participant directory carry.
     *
     * @return Builder<Certificate>
     */
    private function scoped(?int $officeId): Builder
    {
        return Certificate::register([], $officeId);
    }

    /**
     * @return array<string, int>
     */
    private function stats(?int $officeId): array
    {
        return [
            'total' => $this->scoped($officeId)->count(),
            'this_year' => $this->scoped($officeId)->whereYear('generated_at', now()->year)->count(),
            'not_emailed' => $this->scoped($officeId)->awaitingEmail()->count(),
            'verifications' => (int) $this->scoped($officeId)->sum('verification_count'),
        ];
    }

    /**
     * Only trainings that have actually issued something — a filter listing
     * every run would be mostly dead options.
     *
     * @return array<int, array{value: int, label: string}>
     */
    private function issuingTrainings(?int $officeId): array
    {
        return Training::whereIn('id', $this->scoped($officeId)->select('training_id'))
            ->orderByDesc('starts_at')
            ->get()
            ->map(fn (Training $training) => [
                'value' => $training->id,
                'label' => $training->title.' — '.$training->starts_at->format('M Y'),
            ])
            ->all();
    }

    private function authorizeCertificate(Request $request, Certificate $certificate): void
    {
        $officeId = $request->user()->scopedFieldOfficeId();

        abort_if(
            $officeId !== null
                && $certificate->user?->profile?->field_office_id !== $officeId,
            404
        );
    }

    private function mayResend(Request $request): bool
    {
        return in_array(
            $request->user()->role,
            [Role::Admin, Role::SuperAdmin, Role::FieldOffice],
            true
        );
    }

    /**
     * Issue certificates for a whole training in one go.
     */
    public function releaseTraining(Request $request, Training $training): RedirectResponse
    {
        $type = $this->requestedType($request);

        if (! $type->allowedFor($training->mode)) {
            return back()->withErrors(['certificate' => "{$type->label()} is for face-to-face trainings only."]);
        }

        // Asked before queueing: in the job a refusal would only reach the log.
        CertificateSignatory::ensureAvailable($training, $type);

        $officeId = $request->user()->scopedFieldOfficeId();
        $awaiting = CertificateService::awaiting($training, $type, $request->user(), $officeId);

        // Counted separately so the flash message can say what the batch will
        // not cover. Reporting "queued 40" and quietly issuing 37 is how an
        // unpaid fee goes unnoticed until the participant asks where their
        // certificate is.
        $pending = $type->provesCompletion()
            ? (clone $awaiting)->feeCleared()->count()
            : (clone $awaiting)->count();
        $held = (clone $awaiting)->count() - $pending;

        if ($pending === 0) {
            return back()->withErrors([
                'certificate' => $held > 0
                    ? "No certificates can be issued yet — {$held} completed participant(s) are still on an unpaid promissory note."
                    : 'No completed registrations are waiting for a certificate.',
            ]);
        }

        ReleaseCertificates::dispatch(
            $training,
            $request->user(),
            $officeId,
            $type,
        );

        return back()->with('success', $held === 0
            ? "Queued {$pending} certificate(s) for release."
            : "Queued {$pending} certificate(s) for release. {$held} held — the fee is still outstanding.");
    }

    /**
     * Issue a single certificate from the roster.
     */
    public function release(Request $request, Registration $registration): RedirectResponse
    {
        $certificate = CertificateService::release($registration, $request->user(), $this->requestedType($request));

        return back()->with(
            'success',
            "{$certificate->type->label()} {$certificate->certificate_number} issued to {$registration->user->name}."
        );
    }

    /** The format asked for; the Certificate of Completion when none is named. */
    private function requestedType(Request $request): CertificateType
    {
        $request->validate(['type' => ['nullable', Rule::enum(CertificateType::class)]]);

        return $request->enum('type', CertificateType::class) ?? CertificateType::Completion;
    }
}
