<?php

namespace App\Jobs;

use App\Enums\CertificateType;
use App\Models\Training;
use App\Models\User;
use App\Support\CertificateService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Issue certificates for everyone who completed a training.
 *
 * Queued because rendering a few hundred PDFs is far too slow for a request,
 * and each is released independently so one bad row cannot cost the whole
 * batch — a participant with a malformed name should not block their cohort.
 */
class ReleaseCertificates implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly Training $training,
        private readonly User $releasedBy,
        private readonly ?int $fieldOfficeId = null,
        private readonly CertificateType $type = CertificateType::Completion,
    ) {}

    public function handle(): void
    {
        // The same query the controller counted, so the two cannot disagree.
        CertificateService::awaiting($this->training, $this->type, $this->releasedBy, $this->fieldOfficeId)
            ->with(['user', 'training', 'payments'])
            // Filtered here as well as guarded in the service: an outstanding
            // fee is an expected, ordinary state, and letting it surface as a
            // logged exception per row would bury the real failures.
            ->when($this->type->provesCompletion(), fn ($query) => $query->feeCleared())
            ->chunkById(25, function ($registrations) {
                foreach ($registrations as $registration) {
                    try {
                        CertificateService::release($registration, $this->releasedBy, $this->type);
                    } catch (\Throwable $e) {
                        Log::error('Could not release a certificate.', [
                            'registration_id' => $registration->getKey(),
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });
    }
}
