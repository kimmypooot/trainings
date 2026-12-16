<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * IMIS renamed Leyte I and Leyte II to Leyte (Tacloban) and Leyte (Palo).
 * Codes don't change, and a name an office has edited is kept.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}> code => [old, new] */
    private const RENAMES = [
        'lfoi' => ['CSC Field Office - Leyte I', 'CSC Field Office - Leyte (Tacloban)'],
        'lfoii' => ['CSC Field Office - Leyte II', 'CSC Field Office - Leyte (Palo)'],
    ];

    public function up(): void
    {
        foreach (self::RENAMES as $code => [$old, $new]) {
            DB::table('field_offices')->where('code', $code)->where('name', $old)->update(['name' => $new]);
        }
    }

    public function down(): void
    {
        foreach (self::RENAMES as $code => [$old, $new]) {
            DB::table('field_offices')->where('code', $code)->where('name', $new)->update(['name' => $old]);
        }
    }
};
