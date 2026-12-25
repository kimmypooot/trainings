<?php

namespace App\Jobs;

use App\Models\Certificate;
use App\Support\CertificateService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Draws one batch certificate's PDF. */
class RenderCertificate implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly int $certificateId) {}

    public function handle(): void
    {
        $certificate = Certificate::find($this->certificateId);

        if ($certificate !== null) {
            CertificateService::renderIssued($certificate);
        }
    }
}
