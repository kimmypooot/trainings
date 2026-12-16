<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The IMIS employees a superadmin may add as TRAINS staff.
 *
 * Read from IMIS's `GET /api/v1/tims/employees`, which already narrows the
 * list to the field and satellite offices, the ORD and the Human Resource
 * Division. Narrowed again here (ImisStaff::isEligible) rather than trusted,
 * because which offices may hold a TRAINS account is this application's rule
 * and an IMIS change should not widen it silently.
 *
 * Each row is in the field names IMIS's sign-in returns, so ImisStaff builds
 * the account the same way ImisSsoController would on that person's first
 * sign-in. Cached briefly so the form and the POST that follows it read the
 * same list without asking IMIS twice; `fresh` skips the cache.
 */
class ImisDirectory
{
    private const CACHE_KEY = 'imis.directory';

    private const CACHE_SECONDS = 300;

    public static function configured(): bool
    {
        return filled(config('services.imis.directory_url')) && filled(config('services.imis.directory_token'));
    }

    /**
     * Every eligible employee, or null when IMIS is not configured or could
     * not be read — "IMIS is down" must not look like "IMIS has nobody".
     *
     * @return list<array<string, mixed>>|null
     */
    public static function employees(): ?array
    {
        if (! self::configured()) {
            return null;
        }

        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::withToken((string) config('services.imis.directory_token'))
                ->acceptJson()
                ->timeout(10)
                ->get((string) config('services.imis.directory_url'));
        } catch (Throwable $e) {
            Log::warning('IMIS employee list could not be read', ['message' => $e->getMessage()]);

            return null;
        }

        $rows = $response->successful() ? $response->json('data') : null;

        if (! is_array($rows)) {
            Log::warning('IMIS employee list was refused', ['status' => $response->status()]);

            return null;
        }

        $employees = array_values(array_filter(
            $rows,
            fn ($row) => is_array($row) && is_int($row['id'] ?? null) && is_string($row['email'] ?? null)
                && $row['email'] !== '' && ImisStaff::isEligible($row),
        ));

        Cache::put(self::CACHE_KEY, $employees, self::CACHE_SECONDS);

        return $employees;
    }

    /**
     * Those who do not yet have a TRAINS account — by IMIS link or by address.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function unlinked(): ?array
    {
        $employees = self::employees();

        if ($employees === null) {
            return null;
        }

        $linked = User::whereIn('imis_user_id', array_column($employees, 'id'))->pluck('imis_user_id')->all();
        $emails = User::whereIn('email', array_column($employees, 'email'))->pluck('email')->map(fn ($email) => mb_strtolower($email))->all();

        return array_values(array_filter(
            $employees,
            fn (array $row) => ! in_array($row['id'], $linked, true) && ! in_array(mb_strtolower($row['email']), $emails, true),
        ));
    }

    /** @return array<string, mixed>|null */
    public static function find(int $imisUserId): ?array
    {
        foreach (self::employees() ?? [] as $row) {
            if ($row['id'] === $imisUserId) {
                return $row;
            }
        }

        return null;
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
