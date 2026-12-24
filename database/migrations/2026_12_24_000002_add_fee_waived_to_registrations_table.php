<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CSC employees are not charged the training fee. Kept on the registration
     * rather than read off the person, so a registration made while employed
     * stays free after they leave, and SQL and PHP count it the same way.
     */
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->boolean('fee_waived')->default(false)->after('charge_to');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropColumn('fee_waived');
        });
    }
};
