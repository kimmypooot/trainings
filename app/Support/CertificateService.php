<?php

namespace App\Support;

use App\Enums\CertificateType;
use App\Enums\RegistrationStatus;
use App\Enums\TrainingMode;
use App\Jobs\RenderCertificate;
use App\Models\Certificate;
use App\Models\CertificateBatch;
use App\Models\Registration;
use App\Models\Training;
use App\Models\User;
use App\Notifications\CertificateReleased;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Issuing and re-issuing training certificates.
 *
 * The PDF is rendered once at release and stored, rather than generated on each
 * download: the document a participant shows an employer must be byte-identical
 * to the one CSC issued, and a template edit six months from now must not
 * silently change certificates already in circulation.
 *
 * `regenerate()` is the deliberate exception to that, not a contradiction of
 * it: staff sometimes need to correct a certificate that already went out — a
 * typo'd name fixed on the profile after release, a template fix that should
 * reach documents already issued. It is a manual, per-certificate, logged
 * action, never an automatic one, and the certificate number and verification
 * code never change, so the QR on a certificate printed before the fix keeps
 * verifying against the same record.
 */
class CertificateService
{
    /** Certificates live on a private disk and are served through an authorising controller. */
    public const DISK = 'local';

    /**
     * The box the training title wraps within — wider than v1's own 170mm
     * (which the participant's name box, `.el-name` in the template, still
     * uses), so a long title has more room before it wraps at all and less
     * empty margin either side of it once it does. Shared with wrapLines()
     * so the measurement and the box it is measured against cannot drift
     * apart — if this changes, the template's `.el-training` `left`/`width`
     * have to change with it.
     */
    private const TRAINING_TITLE_BOX_WIDTH = 780.0;

    /**
     * How much taller than its own font-size a line of Mirante actually
     * renders at `line-height: 1` — not the 1.0 that number implies.
     *
     * Traced against v1 this would be one MultiCell(…, 9, …) row (9mm, a
     * fixed value independent of font size, since TCPDF's row height is
     * whatever the call states). This is not that: it is a multiplier on
     * the *actual* titleSize in play, calibrated against the real rendered
     * PDF rather than v1's number, because `line-height: 1` on this font
     * turned out not to mean "one font-size tall" — see the note on the
     * base `p` rule. Every gap this template traced against a Mirante
     * element needed noticeably more clearance than the element's own
     * font-size accounted for (confirmed each time by regenerating the
     * actual PDF, not estimated), and a title that wraps onto a third line
     * at a shrunk font-size needs that same disproportionate clearance per
     * extra line, not v1's flat 9mm.
     */
    private const WRAPPED_LINE_HEIGHT_MULTIPLIER = 1.8;

    /** The training-title face, measured against for wrapping — see wrapLines(). */
    private const MIRANTE_FONT = __DIR__.'/../../resources/fonts/Mirante-Bold.ttf';

    /**
     * Issue a certificate for a completed registration.
     *
     * Idempotent on the registration and format: calling it twice returns the
     * existing certificate rather than minting a second number for the same person.
     */
    public static function release(
        Registration $registration,
        User $releasedBy,
        CertificateType $type = CertificateType::Completion,
    ): Certificate {
        OwnRecord::refuse($releasedBy, $registration->user_id, 'certificate');

        $registration->loadMissing(['user', 'training', 'payments']);

        if ($registration->status !== RegistrationStatus::Completed) {
            throw ValidationException::withMessages([
                'certificate' => 'Only a completed registration can be issued a certificate.',
            ]);
        }

        if (! $type->allowedFor($registration->training->mode)) {
            throw ValidationException::withMessages([
                'certificate' => "{$type->label()} is for face-to-face trainings only.",
            ]);
        }

        /*
         * A promissory note buys a seat, not a certificate. The office lets the
         * participant attend on the strength of the note, but the document that
         * proves they attended is withheld until the fee is actually settled —
         * it is the only leverage left once the training is over, and a
         * certificate cannot be recalled after it has been handed out.
         */
        if ($type->provesCompletion() && ! $registration->hasClearedFee()) {
            throw ValidationException::withMessages([
                'certificate' => sprintf(
                    '%s attended on a promissory note. The certificate is held until the fee is paid and verified.',
                    $registration->user->name
                ),
            ]);
        }

        CertificateSignatory::ensureAvailable($registration->training, $type);

        $certificate = self::numbered(function () use ($registration, $releasedBy, $type) {
            $existing = Certificate::where('registration_id', $registration->getKey())
                ->where('type', $type)
                ->lockForUpdate()
                ->first();

            if ($existing?->isReleased()) {
                return $existing;
            }

            return $existing ?? Certificate::create([
                'type' => $type,
                'registration_id' => $registration->getKey(),
                'user_id' => $registration->user_id,
                'training_id' => $registration->training_id,
                'certificate_number' => $type->provesCompletion()
                    ? self::nextNumber($registration->training->starts_at)
                    : null,
                // Random, not sequential: this is the public lookup key, and a
                // guessable one would expose every certificate ever issued.
                'verification_code' => Str::random(32),
                'generated_by' => $releasedBy->getKey(),
            ]);
        });

        if ($certificate->isReleased()) {
            return $certificate;
        }

        $certificate->forceFill([
            'file_path' => self::render($certificate),
            'generated_at' => now(),
            'generated_by' => $releasedBy->getKey(),
        ])->save();

        // A certificate is the one artefact here that circulates outside CSC
        // and cannot be recalled, so its issuance is worth a trail entry even
        // though nothing about it ever changes afterwards.
        ActivityLogger::record(
            'certificate.released',
            $certificate,
            "{$type->label()} {$certificate->certificate_number} issued to {$registration->user->name}.",
            [
                'training_id' => $registration->training_id,
                'registration_id' => $registration->getKey(),
            ],
            $releasedBy,
        );

        $registration->user->notify(new CertificateReleased($certificate));

        $certificate->forceFill(['email_sent_at' => now()])->save();

        return $certificate;
    }

    /**
     * The completed registrations of a run still waiting for this format, for
     * the bulk release and the count shown before it.
     *
     * @return Builder<Registration>
     */
    public static function awaiting(Training $training, CertificateType $type, User $releasedBy, ?int $fieldOfficeId = null): Builder
    {
        return Registration::query()
            ->where('training_id', $training->getKey())
            ->where('status', RegistrationStatus::Completed)
            // Said at registration that they do not need one. Individual
            // release still works if they change their mind.
            ->where('needs_certificate', true)
            // Another officer releases their own; see OwnRecord.
            ->whereNot('user_id', $releasedBy->getKey())
            ->whereDoesntHave('certificates', fn ($query) => $query->where('type', $type)->whereNotNull('generated_at'))
            ->when($fieldOfficeId !== null, fn ($query) => $query->whereHas(
                'user.profile',
                fn ($profile) => $profile->where('field_office_id', $fieldOfficeId)
            ));
    }

    /**
     * The formats HRD may still issue on a registration, for the roster.
     * release() decides; this only keeps the screen from offering a refusal.
     *
     * @return array<int, string>
     */
    public static function issuableTypes(Registration $registration, Training $training): array
    {
        if ($registration->status !== RegistrationStatus::Completed) {
            return [];
        }

        $issued = $registration->certificates->filter(fn (Certificate $certificate) => $certificate->isReleased())->pluck('type');
        $cleared = $registration->hasClearedFee();

        return collect(CertificateType::cases())
            ->filter(fn (CertificateType $type) => $type->allowedFor($training->mode)
                && ($cleared || ! $type->provesCompletion())
                && ! $issued->contains($type))
            ->map->value
            ->values()
            ->all();
    }

    /**
     * Issue to a list of names, for a training that was never registered here.
     *
     * The rows and their numbers are written together; each PDF is then drawn
     * by its own job, so one failure costs one certificate and not the batch.
     *
     * @param  array<string, mixed>  $details  CertificateBatch attributes
     * @param  array<int, array{name: string, position: string|null, agency: string|null}>  $people
     */
    public static function issueBatch(array $details, array $people, User $issuedBy): CertificateBatch
    {
        $batch = new CertificateBatch([...$details, 'created_by' => $issuedBy->getKey()]);

        CertificateSignatory::ensureAvailable($batch, $batch->type);

        self::numbered(function () use ($batch, $people, $issuedBy) {
            $batch->save();

            foreach ($people as $person) {
                Certificate::create([
                    'type' => $batch->type,
                    'certificate_batch_id' => $batch->getKey(),
                    'recipient_name' => $person['name'],
                    'recipient_position' => $person['position'],
                    'recipient_agency' => $person['agency'],
                    'certificate_number' => $batch->type->provesCompletion() ? self::nextNumber($batch->starts_at) : null,
                    'verification_code' => Str::random(32),
                    'generated_by' => $issuedBy->getKey(),
                ]);
            }
        });

        ActivityLogger::record(
            'certificate.batch_issued',
            $batch,
            sprintf('%d × %s issued for “%s”.', count($people), $batch->type->label(), $batch->title),
            ['certificates' => count($people)],
            $issuedBy,
        );

        self::renderBatch($batch);

        return $batch;
    }

    /** Queue whatever in the batch has no PDF yet. Safe to call again after a failure. */
    public static function renderBatch(CertificateBatch $batch): int
    {
        $waiting = $batch->certificates()->whereNull('generated_at')->pluck('id');

        $waiting->each(fn (int $id) => RenderCertificate::dispatch($id));

        return $waiting->count();
    }

    /** Draw a batch certificate's PDF, once. */
    public static function renderIssued(Certificate $certificate): void
    {
        if ($certificate->isReleased()) {
            return;
        }

        $certificate->forceFill(['file_path' => self::render($certificate), 'generated_at' => now()])->save();
    }

    /**
     * Run a transaction that hands out certificate numbers, one at a time:
     * two officers issuing together would otherwise read the same last number.
     *
     * @template T
     *
     * @param  Closure(): T  $issue
     * @return T
     */
    private static function numbered(Closure $issue): mixed
    {
        return Cache::lock('certificate-numbers', 60)->block(30, fn () => DB::transaction($issue));
    }

    /**
     * Re-render an already-issued certificate's PDF from its current data.
     *
     * The number and verification code are untouched — this replaces the
     * file behind them, not the document's identity. `render()` derives the
     * storage path from `verification_code`, which does not change here, so
     * the new PDF lands at the same path and simply overwrites the old one;
     * nothing referencing this certificate (the download link, the QR code,
     * the public verify page) needs to change.
     *
     * Not called from anywhere automatically — see the class docblock.
     */
    public static function regenerate(Certificate $certificate, User $actor): Certificate
    {
        OwnRecord::refuse($actor, $certificate->user_id, 'certificate');

        if (! $certificate->isReleased()) {
            throw ValidationException::withMessages([
                'certificate' => 'Only an already-issued certificate can be regenerated.',
            ]);
        }

        if ($certificate->isRevoked()) {
            throw ValidationException::withMessages([
                'certificate' => 'A revoked certificate cannot be regenerated.',
            ]);
        }

        $certificate->loadMissing(['user', 'training']);

        $certificate->forceFill([
            'file_path' => self::render($certificate),
        ])->save();

        ActivityLogger::record(
            'certificate.regenerated',
            $certificate,
            "{$certificate->reference()} PDF regenerated for {$certificate->holderName()}.",
            [
                'training_id' => $certificate->training_id,
                'registration_id' => $certificate->registration_id,
            ],
            $actor,
        );

        return $certificate;
    }

    /**
     * Withdraw an issued certificate.
     *
     * For a certificate that should never have been released — the wrong
     * participant, a completion recorded in error. A correction to the
     * document itself (a misspelled name) is regenerate(), not this.
     *
     * The record is kept and the verify page keeps finding it, now saying it
     * is revoked: a certificate that simply vanished would look exactly like
     * a forged one to the employer checking it. The participant can no longer
     * download it. The reason is for the office and the trail; the public
     * page says only that it is no longer valid.
     *
     * Final by design — there is no reinstate. Revoking is rare and
     * deliberate, and a reversible withdrawal is one an employer cannot rely
     * on.
     */
    public static function revoke(Certificate $certificate, User $actor, string $reason): Certificate
    {
        OwnRecord::refuse($actor, $certificate->user_id, 'certificate');

        if (! $certificate->isReleased()) {
            throw ValidationException::withMessages([
                'certificate' => 'Only an issued certificate can be revoked.',
            ]);
        }

        return DB::transaction(function () use ($certificate, $actor, $reason) {
            $locked = Certificate::whereKey($certificate->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isRevoked()) {
                throw ValidationException::withMessages([
                    'certificate' => 'This certificate has already been revoked.',
                ]);
            }

            $locked->forceFill([
                'revoked_at' => now(),
                'revoked_by' => $actor->getKey(),
                'revocation_reason' => $reason,
            ])->save();

            $locked->loadMissing('user');

            ActivityLogger::record(
                'certificate.revoked',
                $locked,
                "{$locked->reference()} of {$locked->holderName()} revoked.",
                [
                    'reason' => $reason,
                    'training_id' => $locked->training_id,
                    'registration_id' => $locked->registration_id,
                ],
                $actor,
            );

            return $locked;
        });
    }

    /**
     * Render the PDF and return its path on the private disk.
     */
    private static function render(Certificate $certificate): string
    {
        $certificate->loadMissing(['user.profile', 'training', 'batch']);

        $sheets = array_map(
            fn (CertificateType $sheet) => self::sheet($certificate, $sheet),
            $certificate->type->sheets(),
        );

        $pdf = Pdf::loadView('certificates.default', ['certificate' => $certificate, 'sheets' => $sheets])
            ->setPaper('a4', count($sheets) > 1 ? 'landscape' : 'portrait')
            // Only the characters used: whole fonts were most of each file.
            ->setOption('isFontSubsettingEnabled', true);

        $path = "certificates/{$certificate->verification_code}.pdf";

        Storage::disk(self::DISK)->put($path, $pdf->output());

        return $path;
    }

    /**
     * Everything one drawn sheet prints.
     *
     * @return array<string, mixed>
     */
    private static function sheet(Certificate $certificate, CertificateType $type): array
    {
        $source = $certificate->source();
        $profile = $certificate->user?->profile;
        $holder = mb_strtoupper($certificate->holderName());
        $online = $source->mode === TrainingMode::Online;

        // Dated on the training's last day, as OTRS did, not the day it was released.
        // A null ends_at means a single-day run.
        $given = $source->ends_at ?? $source->starts_at;
        $displayDate = self::displayDateRange($source->starts_at, $given);

        $signatory = CertificateSignatory::for($source, $type);
        $hours = $source->training_hours;

        // Base and floor are v1's own point sizes (26pt→18pt for the name,
        // 24pt→20pt for the title) in px at 96dpi. dompdf cannot measure its
        // own text mid-render, so the size is worked out here, once.
        $titleSize = self::shrinkToFit($source->title, base: 32, min: 27, threshold: 46);
        // Wrapped here rather than by dompdf — see wrapLines().
        $titleLines = self::wrapLines($source->title, self::MIRANTE_FONT, $titleSize, self::TRAINING_TITLE_BOX_WIDTH);
        // A wrapped title and the credit line both push what follows down.
        $titleWrapOffset = (count($titleLines) - 1) * (int) round($titleSize * self::WRAPPED_LINE_HEIGHT_MULTIPLIER);
        $offset = $titleWrapOffset + ($hours ? 32 : 0);

        $givenTop = ($online ? 590 : 567) + $offset;

        $heldClause = match ($source->mode) {
            TrainingMode::Online => "held online via {$source->venue}",
            TrainingMode::Hybrid => 'held via a hybrid (in-person and online) setup',
            TrainingMode::FaceToFace => "held at the {$source->venue}",
        };

        return [
            'view' => $type->value,
            'source' => $source,
            'holder' => $holder,
            'position' => $certificate->recipient_position ?? $profile?->position_title,
            'agency' => $certificate->recipient_agency ?? $profile?->organization_name,
            'number' => $certificate->certificate_number,
            // Small and logo-free: at this size the CSC mark would eat enough
            // modules to stop the code scanning off a printed page.
            'qr' => $type->provesCompletion()
                ? QrCodeBuilder::dataUri($certificate->verificationUrl(), size: 300, withLogo: false)
                : null,
            'given' => $given,
            'givenSuffix' => self::ordinalSuffix($given->day),
            'displayDate' => $displayDate,
            'hours' => $hours,
            'hoursInWords' => $hours ? self::inWords($hours) : null,
            'hoursLabel' => trim("{$source->category} Training Hours"),
            'nameSize' => self::shrinkToFit($holder, base: 35, min: 24, threshold: 28),
            'titleSize' => $titleSize,
            'titleLines' => $titleLines,
            'titleWrapOffset' => $titleWrapOffset,
            'venueLines' => $online
                ? [
                    ['top' => 492 + $offset, 'text' => 'conducted online by the'],
                    ['top' => 518 + $offset, 'text' => config('office.name').' on'],
                    ['top' => 545 + $offset, 'text' => "{$displayDate}."],
                ]
                : [
                    ['top' => 492 + $offset, 'text' => "held on {$displayDate} at the"],
                    ['top' => 522 + $offset, 'text' => "{$source->venue}."],
                ],
            'givenTop' => $givenTop,
            // v1's own floor and ceiling: clear of the text above, and of the
            // mark at the foot of the artwork.
            'signatureTop' => min(max(762, $givenTop + 110), 858),
            'heldClause' => $heldClause,
            'issuedAt' => $online ? config('office.name').', '.config('office.address') : $source->venue,
            'letterSize' => self::shrinkToFit(
                $holder.$source->title.$source->venue,
                // OTRS's 15pt Calibri and 13pt Roboto. In whole points: dompdf
                // draws at one decimal but measures exactly, so 17px (12.75pt)
                // ran a long name into the comma after it.
                base: $type === CertificateType::Appearance ? 15 : 13,
                min: $type === CertificateType::Appearance ? 13 : 11,
                threshold: 160,
            ),
            'signatory' => $signatory,
            'signature' => self::signatureImage($signatory['signature']),
        ];
    }

    /**
     * The e-signature sized to sit over the name without being stretched.
     *
     * @return array{src: string, width: int, height: int}|null
     */
    private static function signatureImage(?string $png): ?array
    {
        if ($png === null) {
            return null;
        }

        [$width, $height] = getimagesizefromstring($png);
        $scale = min(204 / $width, 80 / $height);

        return [
            'src' => 'data:image/png;base64,'.base64_encode($png),
            'width' => (int) round($width * $scale),
            'height' => (int) round($height * $scale),
        ];
    }

    /** Training hours spelled out, 1 to 999. */
    public static function inWords(int $number): string
    {
        $ones = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve',
            'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
        $tens = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];

        return match (true) {
            $number < 20 => $ones[$number],
            $number < 100 => $tens[intdiv($number, 10)].($number % 10 ? '-'.$ones[$number % 10] : ''),
            default => $ones[intdiv($number, 100)].' hundred'.($number % 100 ? ' '.self::inWords($number % 100) : ''),
        };
    }

    /**
     * "1st", "2nd", "3rd", "4th"… for the printed issue date.
     */
    public static function ordinalSuffix(int $day): string
    {
        if ($day % 100 >= 11 && $day % 100 <= 13) {
            return 'th';
        }

        return match ($day % 10) {
            1 => 'st',
            2 => 'nd',
            3 => 'rd',
            default => 'th',
        };
    }

    /**
     * "3 August 2026", or "3–5 August 2026", or "30 July–2 August 2026" —
     * ported from v1's `buildDisplayDate()`. v1 never branches its venue
     * sentence into "held from X to Y"; a multi-day run instead gets one
     * smart date string that a single "held on {date} at the…" line already
     * reads correctly, same-day or not.
     */
    public static function displayDateRange(CarbonInterface $start, CarbonInterface $end): string
    {
        if ($start->isSameDay($end)) {
            return $start->format('j F Y');
        }

        if ($start->isSameMonth($end)) {
            return $start->format('j').'–'.$end->format('j F Y');
        }

        return $start->format('j F').'–'.$end->format('j F Y');
    }

    /**
     * A point size that shrinks as text grows past `threshold` characters,
     * down to `min` — one point for every four characters over, which keeps a
     * long agency name or course title from clipping or wrapping onto a third
     * line inside the fixed box the template gives it.
     */
    private static function shrinkToFit(string $text, int $base, int $min, int $threshold): int
    {
        $over = mb_strlen($text) - $threshold;

        if ($over <= 0) {
            return $base;
        }

        return max($min, $base - intdiv($over, 4));
    }

    /**
     * $text, greedily word-wrapped to fit within $maxWidthPx, set in
     * $fontFile at $fontSizePx — the same question v1's own `getNumLines()`
     * (a TCPDF method, backed by its own font-metrics engine) answers before
     * deciding whether the training title needs to wrap at all. Measured
     * here through GD's `imagettfbbox()`, which is also FreeType-backed and
     * reads the same font file, rather than guessed at.
     *
     * The lines are rendered verbatim in the template — `<br>`-joined,
     * never left as one long string inside a width-constrained box for
     * dompdf to wrap on its own. That was tried first and dompdf's own
     * line-breaking for this custom font measured text noticeably wider
     * than it actually is, wrapping later than it should and overflowing
     * the box (the same class of measurement gap that made letter-spacing
     * push the title off the page — see that note above). Wrapping the text
     * here, once, with the one measurement already known to be correct
     * (it's what decides how far to push the content below), means dompdf
     * only ever has to *place* already-line-broken text, never *break* it.
     *
     * A plain greedy word-wrap — the same algorithm a browser's own line
     * breaking uses for ordinary text without hyphenation.
     *
     * @return array<int, string>
     */
    private static function wrapLines(string $text, string $fontFile, float $fontSizePx, float $maxWidthPx): array
    {
        $words = preg_split('/\s+/', trim($text));
        $lines = [];
        $current = '';

        foreach ($words as $word) {
            $candidate = $current === '' ? $word : "{$current} {$word}";
            $box = imagettfbbox($fontSizePx, 0, $fontFile, $candidate);
            $width = abs($box[2] - $box[0]);

            if ($width > $maxWidthPx && $current !== '') {
                $lines[] = $current;
                $current = $word;
            } else {
                $current = $candidate;
            }
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines === [] ? [$text] : $lines;
    }

    /**
     * The printed, human-readable number.
     *
     * Sequential per year in the style of v1's `certificate_number`, so CSC can
     * quote "certificate 42 of 2026" in correspondence.
     *
     * The prefix is `office.certificate_prefix` rather than a literal string —
     * this codebase is deployed per office, and a deployment that wants a
     * region-coded prefix (CSC8 for Region VIII, say) sets it explicitly. It
     * defaults to CERT.
     */
    private static function nextNumber(CarbonInterface $startsAt): string
    {
        $year = $startsAt->format('Y');
        $prefix = config('office.certificate_prefix');
        $sequence = Certificate::where('certificate_number', 'like', "%-{$year}-%")->count() + 1;

        do {
            $number = sprintf('%s-%s-%05d', $prefix, $year, $sequence);
            $sequence++;
        } while (Certificate::where('certificate_number', $number)->exists());

        return $number;
    }

    /**
     * Record a public verification hit.
     */
    public static function recordVerification(Certificate $certificate, ?string $ip, ?string $agent): void
    {
        $certificate->verifications()->create([
            'verified_at' => now(),
            'ip_address' => $ip,
            'user_agent' => $agent,
        ]);

        $certificate->increment('verification_count');
        $certificate->forceFill(['last_verified_at' => now()])->save();
    }

    public static function recordDownload(Certificate $certificate): void
    {
        $certificate->increment('download_count');
        $certificate->forceFill(['last_downloaded_at' => now()])->save();
    }
}
