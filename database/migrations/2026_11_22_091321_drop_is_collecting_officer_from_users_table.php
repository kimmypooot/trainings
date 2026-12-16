<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The collecting-officer designation is retired.
 *
 * Staff are IMIS employees from a field office, the ORD or HRD, and the
 * offices that take money take it by job: the Field Office within its own
 * jurisdiction, HRD and the superadmin across the region. User::collectsPayments()
 * and seesBankDetails() now read the role alone, so the flag decides nothing
 * and is dropped rather than left as a tick-box that looks like it matters.
 *
 * `down()` restores the column empty. Who held it is not recoverable, and
 * guessing would hand money screens to accounts nobody chose.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_collecting_officer');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_collecting_officer')->default(false)->after('field_office_id');
        });
    }
};
