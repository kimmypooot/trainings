<?php

namespace App\Models;

use App\Enums\CertificateType;
use App\Enums\TrainingMode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Certificates issued to a list of names, for a training or activity that was
 * never registered here. Its columns are named as on Training, which is what
 * lets Certificate::source() hand back either.
 *
 * @property string $title
 * @property string|null $category
 * @property string $venue
 * @property TrainingMode $mode
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property int|null $training_hours
 * @property string|null $signatory_name
 * @property CertificateType $type
 * @property-read User|null $creator
 */
#[Fillable([
    'title', 'category', 'venue', 'mode', 'starts_at', 'ends_at', 'training_hours',
    'signatory_name', 'type', 'created_by',
])]
class CertificateBatch extends Model
{
    protected function casts(): array
    {
        return [
            'mode' => TrainingMode::class,
            'type' => CertificateType::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /** @return HasMany<Certificate, $this> */
    public function certificates(): HasMany
    {
        return $this->hasMany(Certificate::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
