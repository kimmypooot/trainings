<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The training pillar (App\Enums\TrainingPillar).
 *
 * Nullable because every run created before this has none, and there is no
 * honest value a migration could guess for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trainings', function (Blueprint $table) {
            $table->string('pillar', 64)->nullable()->after('category');
        });
    }

    public function down(): void
    {
        Schema::table('trainings', function (Blueprint $table) {
            $table->dropColumn('pillar');
        });
    }
};
