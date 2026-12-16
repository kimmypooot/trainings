<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use App\Support\ImisStaff;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;

/**
 * The staff accounts, as IMIS grants them.
 *
 * Staff are managed in IMIS, not here: who works in TRAINS, in which role and for
 * which office is decided by an access grant on IMIS's "Training Information
 * Management System" application. `database/data/imis-staff.json` is an export
 * of those grants — the Human Resource Division and the field offices of CSC
 * RO VIII, plus the regional office's directors and the system's maintainers —
 * in the same field names IMIS's sign-in returns, so each record goes through
 * the same rules ImisSsoController applies on a real sign-in:
 *
 * - matched on `imis_user_id`, else once on email, and never onto a
 *   participant or an account already linked to someone else;
 * - name and field office read through ImisStaff, so the person's first real
 *   sign-in does not rename them or move them to another office;
 * - no password — they sign in through IMIS;
 * - a Field Office grant on someone whose IMIS unit is not a field office is
 *   skipped, because the sign-in refuses it too and an unscoped field-office
 *   account would see nothing.
 *
 * These replaced the fixed demo logins (admin@, fieldoffice@, management@,
 * superadmin@csc.gov.ph) and the randomised staff SampleUsersSeeder used to
 * make: invented colleagues at invented addresses were accounts nobody in the
 * office could sign in as, beside the real ones who could.
 *
 * Re-runnable. To refresh the file after grants change in IMIS, export the same
 * fields again; an account whose grant was withdrawn is not deleted here,
 * because IMIS refusing its next sign-in is what actually ends its access.
 */
class ImisStaffSeeder extends Seeder
{
    public const PATH = 'data/imis-staff.json';

    public function run(): void
    {
        $seeded = 0;

        foreach (self::records() as $imis) {
            $reason = $this->seed($imis);

            if ($reason === null) {
                $seeded++;
            } else {
                $this->command->warn("Skipped {$imis['email']}: {$reason}");
            }
        }

        $this->command->info("{$seeded} IMIS staff accounts seeded. They sign in through IMIS.");
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function records(): array
    {
        return json_decode(File::get(database_path(self::PATH)), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Null when the account was written, else why it was not. */
    private function seed(array $imis): ?string
    {
        $role = Role::tryFrom((string) ($imis['role_code'] ?? ''));

        if ($role === null || ! $role->isStaff()) {
            return 'IMIS grants no TRAINS staff role.';
        }

        $office = ImisStaff::fieldOffice($imis);

        if ($role === Role::FieldOffice && $office === null) {
            return "Field Office role, but IMIS unit {$imis['office_code']} is not a TRAINS field office.";
        }

        $user = User::where('imis_user_id', $imis['id'])->first();

        if ($user === null) {
            $user = User::where('email', $imis['email'])->first();

            if ($user !== null && ($user->imis_user_id !== null || ! $user->role->isStaff())) {
                return 'the address belongs to another account.';
            }
        }

        $user ??= new User;

        $user->forceFill([
            'imis_user_id' => $imis['id'],
            'name' => ImisStaff::fullName($imis),
            'email' => $imis['email'],
            'role' => $role,
            'field_office_id' => $office->id ?? ($role === Role::FieldOffice ? null : $user->field_office_id),
            'email_verified_at' => $user->email_verified_at ?? now(),
            'is_active' => $user->exists ? $user->is_active : true,
        ])->save();

        return null;
    }
}
