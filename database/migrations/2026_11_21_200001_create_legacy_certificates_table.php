<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Certificates issued by OTRS, kept so they still verify after it is retired.
 *
 * Every certificate OTRS issued carries a QR code pointing at OTRS's own
 * `verify-certificate.php`. When OTRS goes, each of those becomes a document
 * an employer cannot check — which reads exactly like a forgery. These rows
 * are what `tims:import-otrs-certificates` copies across, and what
 * LegacyCertificateController answers that old address from.
 *
 * Its own table rather than rows in `certificates`, on purpose: a TRAINS
 * certificate belongs to a registration, a user and a training, and OTRS
 * participants have no accounts here and their trainings no rows. Forcing
 * them in would mean inventing users and trainings to hang them on. This is
 * a record of a document, denormalised the way OTRS's own repository kept it.
 *
 * Two ways in, because OTRS printed two kinds of QR: newer certificates carry
 * a 64-character `verification_token`; older ones carry whatever query string
 * their URL had, kept here normalised in `legacy_query` so the exact address
 * printed on the paper still resolves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_certificates', function (Blueprint $table) {
            $table->id();
            $table->string('source', 16)->default('otrs');
            $table->string('certificate_number', 64)->unique();
            $table->string('verification_token', 64)->nullable()->unique();
            $table->string('legacy_query', 255)->nullable()->index();
            $table->string('category', 32)->nullable();
            $table->string('participant_name');
            $table->string('training_title', 512);
            $table->string('venue')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->unsignedSmallInteger('hours')->nullable();
            // `valid` or `revoked` — OTRS's `voided`/`revoked` both land on
            // revoked, everything else stays valid.
            $table->string('status', 16)->default('valid');
            $table->dateTime('issued_at')->nullable();
            $table->unsignedInteger('verification_count')->default(0);
            $table->dateTime('last_verified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_certificates');
    }
};
