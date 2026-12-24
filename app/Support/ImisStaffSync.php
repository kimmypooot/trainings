<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps existing staff accounts in step with IMIS between sign-ins.
 *
 * The outcome for each linked account is the one its next sign-in would have:
 * the same details from ImisStaff, or no access where the sign-in would be
 * refused. It never creates an account, and never touches the active state of
 * one a superadmin switched off by hand (`imis_access_ended_at` tells the two
 * apart). When IMIS cannot be read, nothing changes.
 */
class ImisStaffSync
{
    /** @return array{updated: int, ended: int, restored: int}|null null when IMIS could not be read */
    public static function run(): ?array
    {
        $accounts = ImisDirectory::accounts();

        if ($accounts === null) {
            return null;
        }

        $counts = ['updated' => 0, 'ended' => 0, 'restored' => 0];

        foreach (User::whereNotNull('imis_user_id')->whereIn('role', Role::staff())->get() as $user) {
            try {
                foreach (self::sync($user, $accounts[$user->imis_user_id] ?? null) as $outcome) {
                    $counts[$outcome]++;
                }
            } catch (Throwable $e) {
                // One bad record must not hold back everyone after it.
                report($e);
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>|null  $imis
     * @return list<'updated'|'ended'|'restored'>
     */
    private static function sync(User $user, ?array $imis): array
    {
        if ($imis !== null && blank($imis['email'] ?? null)) {
            return [];
        }

        $role = $imis === null ? null : ImisStaff::roleFor($imis);
        $office = $imis === null ? null : ImisStaff::fieldOffice($imis);

        if ($role !== Role::SuperAdmin && self::isLastActiveSuperAdmin($user)) {
            Log::warning('IMIS no longer names the last active super administrator as one; the account was left as it is.', ['user_id' => $user->id]);

            return [];
        }

        if ($role === null || ($role === Role::FieldOffice && $office === null)) {
            return self::end($user, $role === null
                ? 'IMIS no longer gives them a TRAINS role.'
                : 'Their IMIS office does not match a TRAINS field office.');
        }

        $outcomes = [];

        if (! $user->is_active && $user->imis_access_ended_at !== null) {
            $user->forceFill(['is_active' => true, 'imis_access_ended_at' => null])->save();
            ActivityLogger::recordTransition('user.activated', $user, 'deactivated', 'active', "{$user->name} is active again: IMIS gives them a TRAINS role.");
            $outcomes[] = 'restored';
        }

        $details = ImisStaff::details($imis, $role, $office, $user);

        if (User::where('email', $details['email'])->whereKeyNot($user->id)->exists()) {
            Log::warning('An IMIS address belongs to another TRAINS account; it was not changed.', ['user_id' => $user->id]);
            unset($details['email']);
        }

        $before = Arr::only($user->getAttributes(), array_keys($details));
        $user->forceFill($details);
        $changed = array_keys($user->getDirty());

        if ($changed === []) {
            return $outcomes;
        }

        $user->save();

        ActivityLogger::record(
            'user.updated',
            $user,
            sprintf('%s: %s changed in IMIS.', $user->name, implode(', ', $changed)),
            [
                'changed' => $changed,
                'from' => Arr::only($before, $changed),
                'to' => Arr::only($user->getAttributes(), $changed),
            ],
        );

        // The session holds the offices they may work as (ActingFieldOffice), so a move starts a new one.
        if (array_intersect($changed, ['role', 'field_office_id']) !== []) {
            AccountAccess::revoke($user);
        }

        return [...$outcomes, 'updated'];
    }

    /** @return list<'ended'> */
    private static function end(User $user, string $reason): array
    {
        if (! $user->is_active) {
            return [];
        }

        $user->forceFill(['is_active' => false, 'imis_access_ended_at' => now()])->save();
        AccountAccess::revoke($user);
        ActivityLogger::recordTransition('user.deactivated', $user, 'active', 'deactivated', "{$user->name} is now deactivated: {$reason}", ['role' => $user->role->value]);

        return ['ended'];
    }

    private static function isLastActiveSuperAdmin(User $user): bool
    {
        return $user->role === Role::SuperAdmin && $user->is_active
            && User::where('role', Role::SuperAdmin)->where('is_active', true)->whereKeyNot($user->id)->doesntExist();
    }
}
