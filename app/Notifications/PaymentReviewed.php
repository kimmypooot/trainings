<?php

namespace App\Notifications;

use App\Enums\PaymentStatus;
use App\Models\Payment;

class PaymentReviewed extends ParticipantNotification
{
    public function __construct(private readonly Payment $payment) {}

    public function kind(): string
    {
        return $this->payment->status === PaymentStatus::Verified ? 'payment' : 'rejected';
    }

    public function title(object $notifiable): string
    {
        $training = $this->payment->training->title;

        return match (true) {
            $this->isNote() => "Promissory note accepted for “{$training}”",
            $this->payment->status === PaymentStatus::Verified => "Payment received for “{$training}”",
            $this->payment->status === PaymentStatus::Voided => "Your payment record for “{$training}” was changed",
            default => "There is a problem with your payment for “{$training}”",
        };
    }

    private function isNote(): bool
    {
        return $this->payment->status === PaymentStatus::Verified
            && ! $this->payment->payment_method->isSettlement();
    }

    public function body(object $notifiable): string
    {
        if ($this->isNote()) {
            return sprintf(
                'We have accepted your promissory note of PHP %s. The fee is still due, and your certificate is held until it is paid.%s',
                number_format((float) $this->payment->amount, 2),
                $this->joinLine()
            );
        }

        if ($this->payment->status === PaymentStatus::Voided) {
            return sprintf(
                'Our office changed the record of your payment of PHP %s, and it no longer counts towards the fee. Reason: %s. Please contact your field office if this is not right.',
                number_format((float) $this->payment->amount, 2),
                rtrim((string) $this->payment->rejection_reason, '.')
            );
        }

        if ($this->payment->status === PaymentStatus::Verified) {
            return sprintf(
                'We have confirmed your payment of PHP %s. Nothing further is needed.%s',
                number_format((float) $this->payment->amount, 2),
                $this->joinLine()
            );
        }

        return sprintf(
            'Your payment of PHP %s could not be verified. Reason: %s',
            number_format((float) $this->payment->amount, 2),
            $this->payment->rejection_reason ?: 'not stated'
        );
    }

    public function url(object $notifiable): string
    {
        return route('payments.index');
    }

    /**
     * The join link, when verifying this payment is what unlocked it.
     *
     * Verification is the moment a paid online run becomes reachable, so the
     * link rides along with the receipt rather than making the participant go
     * looking for it. The decision of whether they may have it is not retaken
     * here — `mayViewMeetingLink()` is the single rule.
     *
     * Re-read from the database rather than trusted from the loaded relation:
     * this notification is queued, and the registration may have been withdrawn
     * between the officer clicking verify and the mail going out.
     */
    private function joinLine(): string
    {
        $registration = $this->payment->registration?->fresh(['training', 'payments']);

        if ($registration === null || ! $registration->mayViewMeetingLink()) {
            return '';
        }

        $link = $registration->training->meeting_link;

        return blank($link) ? '' : " Your join link for this training: {$link}";
    }
}
