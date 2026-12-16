<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A certificate can be revoked.
 *
 * TRAINS could regenerate an issued certificate but never withdraw one, so a
 * certificate released to somebody who should not have had it stayed valid
 * at the public verify page for as long as the paper existed. OTRS had a
 * `revoked` status for this; TRAINS now has the same, kept as a fact with a
 * date, a person and a reason rather than a status string, because "who
 * withdrew this and why" is the question a dispute asks.
 *
 * Nothing is deleted: the number stays taken and the verify page still finds
 * the record, so a revoked certificate reads as *revoked* rather than as
 * never having existed — which would be indistinguishable from a forgery.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->dateTime('revoked_at')->nullable()->after('generated_by');
            $table->foreignId('revoked_by')->nullable()->after('revoked_at')->constrained('users')->nullOnDelete();
            $table->string('revocation_reason', 500)->nullable()->after('revoked_by');
        });
    }

    public function down(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('revoked_by');
            $table->dropColumn(['revoked_at', 'revocation_reason']);
        });
    }
};
