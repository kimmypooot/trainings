<?php

namespace App\Http\Controllers;

use App\Models\LegacyCertificate;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The address OTRS printed on every certificate it issued, answered by TRAINS.
 *
 * OTRS's QR codes point at `…/verify-certificate.php?token=…` (or, on older
 * certificates, whatever query that URL carried). Once the old host is pointed
 * here — see docs/deployment.md — the same path lands on this controller, so
 * a certificate already in someone's folder keeps verifying without anybody
 * reprinting it. The records come from `tims:import-otrs-certificates`.
 *
 * Rendered with the same page as a TRAINS certificate, so an employer checking
 * either sees one verification screen, which says plainly which system the
 * document came from.
 */
class LegacyCertificateController extends Controller
{
    public function show(Request $request): Response
    {
        $token = $request->string('token')->toString();

        $certificate = $token !== ''
            ? LegacyCertificate::where('verification_token', $token)->first()
            : null;

        $certificate ??= ($query = LegacyCertificate::normaliseQuery($request->query())) !== null
            ? LegacyCertificate::where('legacy_query', $query)->first()
            : null;

        if (! $certificate) {
            throw new NotFoundHttpException('No certificate matches that link.');
        }

        $certificate->forceFill([
            'verification_count' => $certificate->verification_count + 1,
            'last_verified_at' => now(),
        ])->save();

        $days = $certificate->start_date && $certificate->end_date
            ? (int) $certificate->start_date->diffInDays($certificate->end_date) + 1
            : null;

        return Inertia::render('Certificates/Verify', [
            'certificate' => [
                'number' => $certificate->certificate_number,
                'participant' => $certificate->participant_name,
                'training' => $certificate->training_title,
                'venue' => $certificate->venue,
                'starts_at' => $certificate->start_date?->format('d F Y'),
                'ends_at' => ($certificate->end_date ?? $certificate->start_date)?->format('d F Y'),
                'duration_days' => $days,
                'issued_at' => $certificate->issued_at?->format('d F Y'),
                'code' => null,
                'revoked' => $certificate->isRevoked() ? ['at' => null] : null,
                'legacy' => true,
            ],
            'verifiedAt' => now()->format('d F Y \a\t g:i A'),
        ]);
    }
}
