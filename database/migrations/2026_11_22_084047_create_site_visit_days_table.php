<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per calendar day, beside the all-time counter in `site_visits`.
 *
 * The all-time row could answer "how many" and never "when", so the per-day,
 * per-month, per-quarter and per-year breakdown on /admin/visitors needs this.
 * A day is the smallest unit anybody asked for and everything coarser is a sum
 * of days, so this is the only table — no month or year rollups to keep in
 * step. It grows by one row a day: a decade is under four thousand rows.
 *
 * Visits counted before this table existed have no date and cannot be given
 * one; the page reports them as a separate figure rather than inventing a day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_visit_days', function (Blueprint $table) {
            $table->date('day')->primary();
            $table->unsignedInteger('total')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_visit_days');
    }
};
