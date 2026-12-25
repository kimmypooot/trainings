<?php

namespace App\Support;

use App\Enums\CertificateType;
use App\Enums\TrainingMode;
use App\Models\CertificateBatch;
use App\Models\Training;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Who a certificate is signed by, and the e-signature printed over the name.
 *
 * The Director signs a Completion; the HRD chief signs a Certification and an
 * Appearance. Only an online training carries the e-signature: the others are
 * signed by hand. It comes from IMIS, where the signatory saved it, and is
 * printed only over that same person's name.
 */
class CertificateSignatory
{
    private const KEYS = [
        CertificateType::Completion->value => ['imis' => 'director', 'config' => 'default_signatory'],
        CertificateType::Certification->value => ['imis' => 'hrd_chief', 'config' => 'hrd_signatory'],
        CertificateType::Appearance->value => ['imis' => 'hrd_chief', 'config' => 'hrd_signatory'],
    ];

    /**
     * Refuse before anything is issued when the e-signature an online training
     * needs cannot be had. An unsigned certificate would otherwise go out by
     * email, and be the stored copy for good.
     */
    public static function ensureAvailable(Training|CertificateBatch $source, CertificateType $type): void
    {
        foreach ($type->sheets() as $sheet) {
            self::for($source, $sheet);
        }
    }

    /**
     * @param  CertificateType  $sheet  one drawn sheet, so never a merged type
     * @return array{name: string, title: string|null, signature: string|null} `signature` is PNG bytes
     */
    public static function for(Training|CertificateBatch $source, CertificateType $sheet): array
    {
        ['imis' => $key, 'config' => $config] = self::KEYS[$sheet->value];

        // A run may name its own signatory in place of the Director. The office
        // title is not printed under it: that title belongs to somebody else.
        $override = $sheet === CertificateType::Completion ? $source->signatory_name : null;
        $name = $override ?: config("office.{$config}_name");

        $signatory = [
            'name' => $name ?: 'Authorized Signatory',
            'title' => $override || ! $name ? null : config("office.{$config}_title"),
            'signature' => null,
        ];

        // Without the IMIS connection there is nowhere to get one: signed by hand.
        if ($source->mode !== TrainingMode::Online || ! ImisDirectory::configured()) {
            return $signatory;
        }

        $head = self::fromImis()[$key] ?? null;

        if ($head !== null && $name && self::isSamePerson($name, $head)) {
            $signatory['signature'] = self::png($head['signature'] ?? null);
        }

        // A guest signatory is nobody IMIS heads an office with: signed by hand.
        $isGuest = $override && $head !== null && ! self::isSamePerson($name, $head);

        if ($signatory['signature'] === null && ! $isGuest) {
            throw ValidationException::withMessages(['certificate' => match (true) {
                ! $name => 'Set who signs this certificate in Office Details first. Online trainings carry their e-signature.',
                $head === null => 'IMIS does not say who signs this certificate right now, so the e-signature could not be added. Nothing was issued.',
                ! self::isSamePerson($name, $head) => "Office Details says {$name} signs, but IMIS lists ".trim("{$head['fname']} {$head['lname']}").' as head of that office. Correct whichever is out of date. Nothing was issued.',
                default => "{$name} has no e-signature saved in IMIS. They can add it under My Employee Record. Nothing was issued.",
            }]);
        }

        return $signatory;
    }

    /** The first given name and the whole surname, so "ATTY. ANA B. CRUZ" matches Ana Cruz. */
    private static function isSamePerson(string $printed, array $head): bool
    {
        $words = fn (string $name) => preg_split('/[^A-Z0-9]+/', Str::upper(Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $needed = [...array_slice($words((string) ($head['fname'] ?? '')), 0, 1), ...$words((string) ($head['lname'] ?? ''))];

        return count($needed) > 1 && array_diff($needed, $words($printed)) === [];
    }

    private static function png(mixed $encoded): ?string
    {
        $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;

        $size = $bytes === false ? false : @getimagesizefromstring($bytes);

        return $size !== false && $size[2] === IMAGETYPE_PNG ? $bytes : null;
    }

    /**
     * Kept for five minutes so a bulk release asks IMIS once. In memory only:
     * a signature is not left in the cache table or its backups.
     *
     * @return array<string, mixed>
     */
    private static function fromImis(): array
    {
        $signatories = Cache::store('array')->get('imis-signatories') ?? ImisDirectory::signatories();

        // A failed read is not kept: the next attempt should ask again.
        if ($signatories !== null) {
            Cache::store('array')->put('imis-signatories', $signatories, 300);
        }

        return $signatories ?? [];
    }
}
