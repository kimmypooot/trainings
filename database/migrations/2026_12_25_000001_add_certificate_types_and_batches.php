<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The rest of OTRS's certificates: Certification, Appearance and the merged
 * sheets beside Completion, and batches issued to a list of names for a
 * training that was never registered here (agency-requested runs).
 *
 * One table for all of them, so the register, the public check and revocation
 * cover every certificate. A batch certificate has no registration, account or
 * training, hence the nullable keys; an Appearance has no number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_batches', function (Blueprint $table) {
            $table->id();
            // Named as on `trainings`, so a certificate reads either the same way.
            $table->string('title');
            $table->string('category', 64)->nullable();
            $table->string('venue');
            $table->string('mode', 32);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->unsignedSmallInteger('training_hours')->nullable();
            $table->string('signatory_name', 128)->nullable();
            $table->string('type', 32);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('certificates', function (Blueprint $table) {
            $table->string('type', 32)->default('completion')->after('id');
            $table->foreignId('certificate_batch_id')->nullable()->after('training_id')->constrained()->restrictOnDelete();
            $table->string('recipient_name')->nullable()->after('certificate_batch_id');
            $table->string('recipient_position')->nullable()->after('recipient_name');
            $table->string('recipient_agency')->nullable()->after('recipient_position');
            $table->unsignedBigInteger('registration_id')->nullable()->change();
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->unsignedBigInteger('training_id')->nullable()->change();
            $table->string('certificate_number', 64)->nullable()->change();
            // Added before the old one goes: the foreign key needs an index throughout.
            $table->unique(['registration_id', 'type']);
        });

        Schema::table('certificates', function (Blueprint $table) {
            $table->dropUnique(['registration_id']);
        });

        Schema::table('trainings', function (Blueprint $table) {
            $table->unsignedSmallInteger('training_hours')->nullable()->after('duration_days');
        });

        Schema::table('office_settings', function (Blueprint $table) {
            $table->string('hrd_signatory_name', 128)->nullable()->after('default_signatory_title');
            $table->string('hrd_signatory_title', 128)->nullable()->after('hrd_signatory_name');
        });
    }

    /**
     * The nullable columns stay nullable: by then there may be certificates
     * without a number or an account, and putting NOT NULL back would mean
     * deleting issued documents. The one-per-registration index stays off for
     * the same reason.
     */
    public function down(): void
    {
        Schema::table('office_settings', fn (Blueprint $table) => $table->dropColumn(['hrd_signatory_name', 'hrd_signatory_title']));
        Schema::table('trainings', fn (Blueprint $table) => $table->dropColumn('training_hours'));

        Schema::table('certificates', fn (Blueprint $table) => $table->index('registration_id'));
        Schema::table('certificates', function (Blueprint $table) {
            $table->dropUnique(['registration_id', 'type']);
            $table->dropConstrainedForeignId('certificate_batch_id');
            $table->dropColumn(['type', 'recipient_name', 'recipient_position', 'recipient_agency']);
        });

        Schema::dropIfExists('certificate_batches');
    }
};
