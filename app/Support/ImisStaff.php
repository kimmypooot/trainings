<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\FieldOffice;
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
     * The role a new account starts with.
     *
     * The TRAINS role IMIS already grants wins, because the sign-in rewrites the
     * role from that grant every time — pre-filling anything else would be
     * undone the moment the person signs in. Without a grant, the office says
     * it: a field office's staff are Field Office, the ORD's directors are
     * Management, and HRD, which runs the trainings, is Administrator.
     */
    public static function roleFor(array $imis): ?Role
    {
        $granted = Role::tryFrom((string) ($imis['role_code'] ?? ''));

        if ($granted !== null && $granted->isStaff()) {
            return $granted;
        }

        return match (true) {
            in_array($imis['office_type'] ?? null, ['field_office', 'satellite_office'], true) => Role::FieldOffice,
            ($imis['office_code'] ?? null) === 'ORD' => Role::Management,
            ($imis['office_code'] ?? null) === 'HRD' => Role::Admin,
            default => null,
        };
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
