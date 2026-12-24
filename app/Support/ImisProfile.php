<?php

namespace App\Support;

use App\Models\Agency;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * A CSC employee's profile form, started from their IMIS record so they do
 * not retype what the office already holds.
 *
 * It only fills in the form. Nothing is saved until the person has checked it
 * and given consent, and a value the form would refuse is left out, so they are
 * asked for it rather than bounced on it.
 */
class ImisProfile
{
    private const LEVELS = ['first' => '1st Level', 'third' => '3rd Level'];

    private const STATUSES = [
        'permanent' => 'Permanent', 'temporary' => 'Temporary', 'coterminous' => 'Coterminous',
        'casual' => 'Casual', 'contractual' => 'Contractual',
        'job_order' => 'Job Order / Contract of Service', 'contract_of_service' => 'Job Order / Contract of Service',
    ];

    /** @return array<string, int|string> Form fields to start from; empty when IMIS has nothing to say. */
    public static function prefill(User $user): array
    {
        $imis = $user->imis_user_id === null ? null : ImisDirectory::profile($user->imis_user_id);

        if ($imis === null) {
            return [];
        }

        $form = [
            'first_name' => $imis['first_name'] ?? null,
            'middle_name' => $imis['middle_name'] ?? null,
            'last_name' => $imis['last_name'] ?? null,
            'suffix' => self::oneOf(ProfileOptions::suffixes(), $imis['name_extension'] ?? null),
            'date_of_birth' => $imis['birthday'] ?? null,
            'sex' => self::oneOf(ProfileOptions::sexes(), $imis['sex'] ?? null),
            'is_pwd' => ($imis['is_pwd'] ?? null) === true ? 'Yes' : null,
            'civil_status' => self::oneOf(ProfileOptions::civilStatuses(), $imis['civil_status'] ?? null),
            'mobile_number' => self::mobile($imis['mobile_no'] ?? null),
            ...self::post($imis),
            // A field office's own address, never the regional office's in its place.
            'organization_address' => ($imis['office_type'] ?? null) === 'regional_support_unit'
                ? config('office.address')
                : ImisStaff::fieldOffice($imis)?->address,
            ...self::employer(),
            ...PhilippineGeography::locate($imis['city'] ?? null, $imis['province'] ?? null),
        ];

        return array_filter($form, fn ($value) => filled($value));
    }

    /**
     * Bring a saved profile's post up to date, at each IMIS sign-in: a
     * promotion or new appointment is HR's to record, not the person's to
     * retype. Personal details stay as the person gave them, and anything IMIS
     * does not know is left alone.
     */
    public static function refreshPost(User $user): void
    {
        $profile = $user->profile;
        $imis = $profile === null || $user->imis_user_id === null ? null : ImisDirectory::profile($user->imis_user_id);

        if ($imis === null) {
            return;
        }

        $post = array_filter(self::post($imis), fn ($value) => filled($value));

        if (isset($post['position_title'])) {
            // As ProfileService::save() stores it.
            $post['position_title'] = mb_strtoupper($post['position_title']);
        }

        $before = $profile->only(array_keys($post));
        $changed = array_keys(array_diff_assoc($post, $before));

        if ($changed === []) {
            return;
        }

        $profile->forceFill($post)->save();

        // Values only for what the staff edit of a profile also shows; the salary grade is named, not copied.
        $shown = array_flip(array_intersect($changed, ['position_title', 'employment_status']));

        ActivityLogger::record(
            'participant.profile_updated',
            $user,
            sprintf("%s's profile updated from IMIS: %s.", $user->name, implode(', ', $changed)),
            ['changed' => $changed, 'from' => array_intersect_key($before, $shown), 'to' => array_intersect_key($post, $shown)],
        );
    }

    /**
     * What HR records about the person's post, in the form's own terms.
     *
     * @param  array<string, mixed>  $imis
     * @return array{position_title: string|null, salary_grade: string|null, position_level: string|null, employment_status: string|null}
     */
    private static function post(array $imis): array
    {
        // Job order and contract of service workers hold no graded post.
        $noGrade = in_array($imis['employment_status'] ?? null, ['job_order', 'contract_of_service'], true) ? 'Not Applicable' : null;

        return [
            'position_title' => $imis['position'] ?? null,
            'salary_grade' => $noGrade ?? self::oneOf(ProfileOptions::salaryGrades(), 'SG '.($imis['salary_grade'] ?? '')),
            // IMIS says "second level" without saying whether the post supervises; only heading an office settles it.
            'position_level' => $noGrade ?? self::LEVELS[$imis['position_level'] ?? '']
                ?? (($imis['heads_office'] ?? false) ? '2nd Level (Supervisory)' : null),
            'employment_status' => self::STATUSES[$imis['employment_status'] ?? ''] ?? null,
        ];
    }

    /**
     * This office's own row on the agency list, matched on its name with the
     * punctuation left out ("… Commission - Regional Office …").
     *
     * @return array<string, int|string|null>
     */
    private static function employer(): array
    {
        $own = Str::slug((string) config('office.name'));
        $agency = Agency::query()->active()->get()->first(fn (Agency $agency) => Str::slug($agency->name) === $own);

        return $agency === null ? [] : [
            'agency_id' => $agency->id,
            'organization_name' => $agency->name,
            'sector' => $agency->sector,
            'field_office_id' => $agency->field_office_id,
        ];
    }

    /** @param  array<int, string>  $options */
    private static function oneOf(array $options, ?string $value): ?string
    {
        return collect($options)->first(fn (string $option) => strcasecmp($option, trim((string) $value)) === 0);
    }

    private static function mobile(?string $value): ?string
    {
        $number = preg_replace('/^(63|0)?(9\d{9})$/', '0$2', (string) preg_replace('/\D/', '', (string) $value));

        return preg_match('/^09\d{9}$/', (string) $number) ? $number : null;
    }
}
