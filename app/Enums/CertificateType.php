<?php

namespace App\Enums;

/**
 * The certificate formats OTRS issued, carried over.
 *
 * The merged ones are a single landscape sheet with the certificate on the
 * left and the Appearance on the right, under one number.
 */
enum CertificateType: string
{
    case Completion = 'completion';
    case Certification = 'certification';
    case Appearance = 'appearance';
    case Merged = 'merged';
    case MergedCertification = 'merged_certification';

    public function label(): string
    {
        return match ($this) {
            self::Completion => 'Certificate of Completion',
            self::Certification => 'Certification',
            self::Appearance => 'Certificate of Appearance',
            self::Merged => 'Completion + Appearance',
            self::MergedCertification => 'Certification + Appearance',
        };
    }

    /**
     * An Appearance says only that somebody was there: it carries no number and
     * no QR code, does not wait for the fee, and never stands in for the
     * certificate of the training.
     */
    public function provesCompletion(): bool
    {
        return $this !== self::Appearance;
    }

    /** The sheets drawn, left to right. */
    public function sheets(): array
    {
        return match ($this) {
            self::Merged => [self::Completion, self::Appearance],
            self::MergedCertification => [self::Certification, self::Appearance],
            default => [$this],
        };
    }

    /** OTRS offered the merged sheets for face-to-face trainings only. */
    public function allowedFor(TrainingMode $mode): bool
    {
        return count($this->sheets()) === 1 || $mode === TrainingMode::FaceToFace;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(?TrainingMode $mode = null): array
    {
        return array_values(array_map(
            fn (self $type) => ['value' => $type->value, 'label' => $type->label()],
            array_filter(self::cases(), fn (self $type) => $mode === null || $type->allowedFor($mode)),
        ));
    }
}
