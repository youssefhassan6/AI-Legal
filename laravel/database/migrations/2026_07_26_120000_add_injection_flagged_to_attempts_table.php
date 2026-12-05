<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records that a submission looked like an attempt to instruct the assessor.
 *
 * Advisory only — it never affects the score. Existing rows get false, which is
 * accurate rather than reassuring: detection did not exist when they were
 * written, so the flag says "not detected", not "known clean".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attempts', function (Blueprint $table) {
            $table->boolean('injection_flagged')->default(false)->after('next_action');
        });
    }

    public function down(): void
    {
        Schema::table('attempts', function (Blueprint $table) {
            $table->dropColumn('injection_flagged');
        });
    }
};
