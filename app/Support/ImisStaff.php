<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\FieldOffice;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * How an IMIS user record becomes a TRAINS staff account's name and office.
 *
 * Two places build staff accounts from IMIS data: ImisSsoController on every
 * sign-in, from the record IMIS returns for a token, and ImisStaffSeeder, from
 * `database/data/imis-staff.json`, which is an export of the same fields. Both
 * read the record through here so a seeded account is exactly the account the
 * person's first sign-in would have made — otherwise that first sign-in would
 * quietly rename them or move them to another office.
 */
class ImisStaff
{
    /** "First M. Last", the way ProfileController composes `users.name`. */
    public static function fullName(array $imis): string
    {
        $middle = trim((string) ($imis['mname'] ?? ''));

        return collect([
            trim((string) ($imis['fname'] ?? '')),
            $middle === '' ? null : Str::upper(Str::substr($middle, 0, 1)).'.',
            trim((string) ($imis['lname'] ?? '')),
        ])->filter()->implode(' ') ?: (string) ($imis['username'] ?? 'Staff');
    }

    /**
     * Whether the person's IMIS office is one TRAINS staff come from: a field or
     * satellite office, the ORD, or the Human Resource Division.
     */
    public static function isEligible(array $imis): bool
    {
        return in_array($imis['office_type'] ?? null, ['field_office', 'satellite_office'], true)
            || in_array($imis['office_code'] ?? null, ['ORD', 'HRD'], true);
    }

    /**
     * The TRAINS role IMIS grants this person, or null when it grants none.
     *
     * IMIS is the only place staff roles are decided, so nothing is inferred
     * from the office: anyone without a grant signs in as a participant.
     */
    public static function roleFor(array $imis): ?Role
    {
        $granted = Role::tryFrom((string) ($imis['role_code'] ?? ''));

        return $granted?->isStaff() ? $granted : null;
    }

    /**
     * What IMIS decides about an account, for the sign-in and the sync alike.
     *
     * @return array{name: string, email: string, role: Role, field_office_id: int|null}
     */
    public static function details(array $imis, Role $role, ?FieldOffice $office, User $user): array
    {
        return [
            'name' => self::fullName($imis),
            'email' => $imis['email'],
            'role' => $role,
            // Region-wide roles can have no office; keep what is known if IMIS has none.
            'field_office_id' => $office->id ?? (in_array($role, [Role::FieldOffice, Role::Participant], true) ? null : $user->field_office_id),
        ];
    }

    /**
     * The TRAINS field office for the person's IMIS unit. Only a field or
     * satellite office maps to one; an HRD or ORD unit is region-wide.
     */
    public static function fieldOffice(array $imis): ?FieldOffice
    {
        return in_array($imis['office_type'] ?? null, ['field_office', 'satellite_office'], true)
            ? FieldOffice::where('imis_code', $imis['office_code'] ?? '')->first()
            : null;
    }
}
