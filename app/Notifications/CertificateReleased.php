<?php

namespace App\Notifications;

use App\Models\Certificate;

class CertificateReleased extends ParticipantNotification
{
    public function __construct(private readonly Certificate $certificate) {}

    public function kind(): string
    {
        return 'certificate';
    }

    public function title(object $notifiable): string
    {
        $document = $this->certificate->type->provesCompletion() ? 'certificate' : 'Certificate of Appearance';

        return "Your {$document} for “{$this->certificate->training->title}” is ready";
    }

    public function body(object $notifiable): string
    {
        if (! $this->certificate->type->provesCompletion()) {
            return 'Your Certificate of Appearance has been issued. It confirms you attended, and does not take the place of your certificate of training.';
        }

        return sprintf(
            'Certificate %s has been issued. Anyone can confirm it is genuine by scanning the QR code on the document.',
            $this->certificate->certificate_number
        );
    }

    public function url(object $notifiable): string
    {
        return route('certificates.index');
    }

    public function action(object $notifiable): ?string
    {
        return 'Download my certificate';
    }
}
