<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One official receipt can cover several participants.
 *
 * `payments.or_number` was unique on the reasoning that the same number on two
 * rows is a typing slip or a double entry. In practice the office issues one
 * OR for a group — an agency paying for several of its people — and each of
 * them is a payment of their own, so the constraint refused the second
 * participant on a receipt that was perfectly real. The controllers stopped
 * validating uniqueness at the same time; this drops the index behind them,
 * without which the database would still refuse the row.
 *
 * A plain index replaces it: the payment queue searches and the exports sort
 * on this column, so it still wants one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['or_number']);
            $table->index('or_number');
        });
    }

    /**
     * Fails if shared OR numbers have been recorded since, which is correct:
     * putting the constraint back would mean deciding which participant on a
     * group receipt loses it, and a migration cannot make that call.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['or_number']);
            $table->unique('or_number');
        });
    }
};
