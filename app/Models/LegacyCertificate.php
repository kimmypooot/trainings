<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A certificate OTRS issued, kept so it still verifies — see the
 * `create_legacy_certificates_table` migration for why this is not a row in
 * `certificates`.
 *
 * @property string $certificate_number
 * @property string|null $verification_token
 * @property string|null $legacy_query
 * @property string $participant_name
 * @property string $training_title
 * @property string|null $venue
 * @property Carbon|null $start_date
 * @property Carbon|null $end_date
 * @property int|null $hours
 * @property string $status
 * @property Carbon|null $issued_at
 */
#[Fillable([
    'source', 'certificate_number', 'verification_token', 'legacy_query', 'category',
    'participant_name', 'training_title', 'venue', 'start_date', 'end_date', 'hours',
    'status', 'issued_at',
])]
class LegacyCertificate extends Model
{
    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'issued_at' => 'datetime',
            'last_verified_at' => 'datetime',
        ];
    }

    public function isRevoked(): bool
    {
        return $this->status === 'revoked';
    }

    /**
     * A query string reduced to one spelling, so the address printed on the
     * paper matches however the browser re-encodes it: keys sorted, values
     * kept, nothing else.
     *
     * @param  array<string, mixed>  $query
     */
    public static function normaliseQuery(array $query): ?string
    {
        $query = array_filter($query, fn ($value) => is_scalar($value) && $value !== '');

        if ($query === []) {
            return null;
        }

        ksort($query);

        return mb_substr(http_build_query($query), 0, 255);
    }
}
