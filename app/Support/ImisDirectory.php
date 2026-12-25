<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The IMIS employees who may work in TRAINS.
 *
 * Read from IMIS's `GET /api/v1/tims/employees`, which already narrows the
 * list to the field and satellite offices, the ORD and the Human Resource
 * Division, and narrowed again here (ImisStaff::isEligible) rather than
 * trusted. It is only a view: the account itself is made by ImisSsoController
 * at the person's first sign-in, from the same fields.
 */
class ImisDirectory
{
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
        $rows = self::read('data');

        return $rows === null ? null : array_values(array_filter(
            $rows,
            fn ($row) => is_array($row) && is_int($row['id'] ?? null) && is_string($row['email'] ?? null)
                && $row['email'] !== '' && ImisStaff::isEligible($row),
        ));
    }

    /**
     * Everyone holding a TRAINS role in IMIS, whatever their office, by IMIS
     * id. Null when it could not be read, and also when it is empty: somebody
     * always holds a role, so an empty answer is a fault, not a fact.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public static function accounts(): ?array
    {
        $rows = array_filter(self::read('accounts') ?? [], fn ($row) => is_array($row) && is_int($row['id'] ?? null));

        return $rows === [] ? null : array_column($rows, null, 'id');
    }

    /**
     * One employee's own details, for their profile form (ImisProfile). Null
     * when IMIS cannot be read: the form is then simply filled in by hand.
     *
     * @return array<string, mixed>|null
     */
    public static function profile(int $imisUserId): ?array
    {
        // Short, because the person is waiting on the page.
        $row = self::read('data', "/{$imisUserId}/profile", 4);

        return ($row['id'] ?? null) === $imisUserId ? $row : null;
    }

    /**
     * The Director and the HRD chief with their saved e-signatures, for
     * CertificateSignatory. Null when IMIS cannot be read.
     *
     * @return array<string, mixed>|null
     */
    public static function signatories(): ?array
    {
        return self::read('data', '/signatories');
    }

    /** @return array<mixed>|null */
    private static function read(string $list, string $path = '', int $timeout = 10): ?array
    {
        if (! self::configured()) {
            return null;
        }

        try {
            $response = Http::withToken((string) config('services.imis.directory_token'))
                ->acceptJson()
                ->timeout($timeout)
                ->get(rtrim((string) config('services.imis.directory_url'), '/').$path);
        } catch (Throwable $e) {
            Log::warning('IMIS employee list could not be read', ['message' => $e->getMessage()]);

            return null;
        }

        $rows = $response->successful() ? $response->json($list) : null;

        if (! is_array($rows)) {
            Log::warning('IMIS employee list was refused', ['status' => $response->status(), 'list' => $list]);

            return null;
        }

        return $rows;
    }

    /**
     * Those IMIS grants a TRAINS role who have no account here yet, with what
     * their first sign-in would make of them and, in `problem`, why it would
     * be refused. The matching mirrors ImisSsoController::account().
     *
     * @return list<array{id: int, name: string, role: string, role_label: string, office: string|null, problem: string|null}>|null
     */
    public static function awaitingFirstSignIn(): ?array
    {
        $employees = self::employees();

        if ($employees === null) {
            return null;
        }

        $accounts = User::whereIn('imis_user_id', array_column($employees, 'id'))
            ->orWhereIn('email', array_column($employees, 'email'))
            ->get(['id', 'imis_user_id', 'email', 'role']);
        $linked = $accounts->filter(fn (User $user) => $user->role->isStaff())->pluck('imis_user_id')->filter()->all();
        $byEmail = $accounts->keyBy(fn (User $user) => mb_strtolower($user->email));

        $waiting = [];

        foreach ($employees as $imis) {
            $role = ImisStaff::roleFor($imis);
            $match = $byEmail->get(mb_strtolower($imis['email']));

            if ($role === null || in_array($imis['id'], $linked, true)) {
                continue;
            }

            // A staff account not linked yet: their sign-in links it, and it is already listed.
            if ($match !== null && $match->imis_user_id === null && $match->role->isStaff()) {
                continue;
            }

            $waiting[] = [
                'id' => $imis['id'],
                'name' => ImisStaff::fullName($imis),
                'role' => $role->value,
                'role_label' => $role->label(),
                'office' => $imis['office_name'] ?? $imis['office_code'] ?? null,
                'problem' => match (true) {
                    $match !== null && $match->imis_user_id !== $imis['id'] => 'Cannot sign in: another TRAINS account uses their email address.',
                    $role === Role::FieldOffice && ImisStaff::fieldOffice($imis) === null => 'Cannot sign in: their IMIS office does not match a TRAINS field office.',
                    default => null,
                },
            ];
        }

        return $waiting;
    }
}
