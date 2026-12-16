<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The collecting-officer role is gone — from `App\Enums\Role` here, and from
 * TRAINS's roles in IMIS — so no account may keep it: a `role` value the enum
 * does not hold fails to cast, and every page that reads the user errors.
 *
 * Anyone left on it becomes Field Office **with no office**, which fails
 * closed: `scopedFieldOfficeId()` resolves to 0 and the account sees no
 * participant at all. This migration cannot know which office they belong to,
 * and guessing would either hand them the region or the wrong office. Their
 * next sign-in through IMIS rewrites both role and office from IMIS's grant,
 * which IMIS's own migration has already moved off the role by office.
 *
 * Not reversible: which accounts held the role is not kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->where('role', 'collecting-officer')
            ->update(['role' => 'field-office', 'field_office_id' => null, 'updated_at' => now()]);
    }

    public function down(): void
    {
        //
    }
};
