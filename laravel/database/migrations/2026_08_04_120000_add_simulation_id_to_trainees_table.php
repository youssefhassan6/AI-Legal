<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * المحاكاة التي يجريها المتدرب.
 *
 * الافتراضي 'builtin' لا فارغ: كل متدرب موجود قبل هذه الميزة يكمل قضيته الحالية
 * بلا أي تغيير في مهمته أو محاولاته — وهو الشرط الذي تسقط عليه الميزة كلها إن
 * أُخطئ فيه (FR-020).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trainees', function (Blueprint $table) {
            $table->string('simulation_id')->default('builtin')->index()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('trainees', function (Blueprint $table) {
            $table->dropColumn('simulation_id');
        });
    }
};
