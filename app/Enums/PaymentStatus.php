<?php

namespace App\Enums;

/**
 * Ported from v1's `payments.status`.
 */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case Verified = 'verified';
    case Rejected = 'rejected';
    /** Accepted, then taken back by staff. Kept for its receipt; counts for nothing. */
    case Voided = 'voided';

    /**
     * The words the office already uses for these, carried over from OTRS.
     *
     * The Field Office worked in "Pending / Paid / Promissory Note" there for
     * years, and "Verified" and "Rejected" were two new words for the same
     * two things. "Returned" rather than "Rejected" because that is what
     * happens — the participant corrects it and sends it back — and a
     * participant reading "Rejected" beside their own payment reads it as
     * final. A verified promissory note is not "Paid"; see
     * Payment::statusLabel(), which is what every screen should read.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'For Verification',
            self::Verified => 'Paid',
            self::Rejected => 'Returned',
            self::Voided => 'Voided',
        };
    }

    public function isPending(): bool
    {
        return $this === self::Pending;
    }

    /** Only a verified payment can back a refund. */
    public function isRefundable(): bool
    {
        return $this === self::Verified;
    }

    /**
     * Whether the participant may correct and resubmit this payment.
     *
     * Rejected only, matching SupervisoryDocumentStatus::allowsResubmission():
     * a payment still Pending is under review right now, and letting the
     * details shift under a collecting officer mid-decision is the race
     * PaymentService::decide() already locks against — the participant's
     * correction belongs after a verdict, not during one. This is the one
     * loop in the payment lifecycle, the same way a rejected supporting
     * document is the one loop in that one: the mistake that sent it back
     * (the wrong screenshot, a mistyped reference number) is exactly the kind
     * a participant can see and fix themselves, and until this existed the
     * only way back from it was asking the office to intervene.
     */
    public function allowsResubmission(): bool
    {
        return $this === self::Rejected;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $status) => ['value' => $status->value, 'label' => $status->label()],
            self::cases()
        );
    }
}
