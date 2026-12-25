<?php

namespace App\Models;

use App\Enums\CertificateType;
use Database\Factories\CertificateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What `casts()` cannot tell Larastan about this model's relations — see
 * CLAUDE.md's note on `casts()` vs the `$casts` property. Without these,
 * `->user` and `->training` resolve to the base `Model`, and every
 * `->name`/`->title`/`->signatory_name` read off them looks undefined.
 *
 * A batch certificate has no account, training or registration: read the
 * name through holderName() and the training through source().
 *
 * @property CertificateType $type
 * @property string|null $certificate_number
 * @property-read User|null $user
 * @property-read Training|null $training
 * @property-read Registration|null $registration
 * @property-read CertificateBatch|null $batch
 * @property Carbon|null $revoked_at
 * @property Carbon|null $generated_at
 * @property-read User|null $revoker
 */
#[Fillable([
    'type', 'registration_id', 'user_id', 'training_id', 'certificate_batch_id',
    'recipient_name', 'recipient_position', 'recipient_agency', 'certificate_number', 'verification_code',
    'file_path', 'generated_at', 'generated_by', 'email_sent_at',
])]
class Certificate extends Model
{
    /** @use HasFactory<CertificateFactory> */
    use HasFactory;

    // As the column's default, so a new instance has a type before it is re-read.
    protected $attributes = ['type' => 'completion'];

    protected function casts(): array
    {
        return [
            'type' => CertificateType::class,
            'generated_at' => 'datetime',
            'email_sent_at' => 'datetime',
            'last_downloaded_at' => 'datetime',
            'last_verified_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Withdrawn by HRD — see CertificateService::revoke(). A revoked
     * certificate is still released (the paper exists) but is no longer
     * valid, and every screen that offers it must say so.
     */
    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function training(): BelongsTo
    {
        return $this->belongsTo(Training::class);
    }

    /**
     * The register's filters, shared by the screen, its export and the ZIP so
     * the file always matches the rows. Released certificates only: a row with
     * no file is a half-finished release, not one anybody can be shown.
     *
     * @param  Builder<Certificate>  $query
     * @param  array{search?: ?string, training?: ?string, batch?: ?string, type?: ?string, emailed?: ?string, year?: ?string}  $filters
     */
    public function scopeRegister(Builder $query, array $filters, ?int $officeId): void
    {
        $query->whereNotNull('generated_at')
            ->when($officeId !== null, fn ($query) => $query->whereHas(
                'user.profile',
                fn ($profile) => $profile->where('field_office_id', $officeId)
            ))
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(fn ($inner) => $inner
                ->where('certificate_number', 'like', "%{$search}%")
                ->orWhere('recipient_name', 'like', "%{$search}%")
                ->orWhereHas('user', fn ($user) => $user
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                )
                ->orWhereHas('training', fn ($training) => $training->where('title', 'like', "%{$search}%"))
                ->orWhereHas('batch', fn ($batch) => $batch->where('title', 'like', "%{$search}%"))
            ))
            ->when($filters['training'] ?? null, fn ($query, $id) => $query->where('training_id', $id))
            ->when($filters['batch'] ?? null, fn ($query, $id) => $query->where('certificate_batch_id', $id))
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when(($filters['emailed'] ?? null) === '1', fn ($query) => $query->whereNotNull('email_sent_at'))
            ->when(($filters['emailed'] ?? null) === '0', fn ($query) => $query->awaitingEmail())
            ->when($filters['year'] ?? null, fn ($query, $year) => $query->whereYear('generated_at', $year));
    }

    /**
     * Never sent, and somebody to send it to: a batch certificate has no account.
     *
     * @param  Builder<Certificate>  $query
     */
    public function scopeAwaitingEmail(Builder $query): void
    {
        $query->whereNull('email_sent_at')->whereNotNull('user_id');
    }

    /** @return BelongsTo<CertificateBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(CertificateBatch::class, 'certificate_batch_id');
    }

    /** What it certifies: the training registered for, or the batch it was issued in. */
    public function source(): Training|CertificateBatch
    {
        return $this->batch ?? $this->training;
    }

    public function holderName(): string
    {
        return $this->recipient_name ?? $this->user->name;
    }

    /** What to call it in a sentence or a file name; an Appearance has no number. */
    public function reference(): string
    {
        return $this->certificate_number ?? $this->type->label();
    }

    public function verifications(): HasMany
    {
        return $this->hasMany(CertificateVerification::class);
    }

    /** The public verification URL, printed on the document as a QR code. */
    public function verificationUrl(): string
    {
        return route('certificates.verify', ['code' => $this->verification_code]);
    }

    public function isReleased(): bool
    {
        return $this->generated_at !== null && $this->file_path !== null;
    }
}
