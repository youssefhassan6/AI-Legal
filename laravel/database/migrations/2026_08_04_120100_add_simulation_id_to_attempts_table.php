<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * المحاكاة التي تنتمي إليها المهمة المُقيَّمة — سجل تاريخي لا مرجع حيّ.
 *
 * مكرَّرة عمداً بدل اشتقاقها من المتدرب: محتوى المهمة صار قابلاً للتحرير بعد
 * التقييم، ودرجةٌ لا يُعرف على أي قضية أُخذت درجة لا تقرأ (FR-028).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attempts', function (Blueprint $table) {
            $table->string('simulation_id')->default('builtin')->after('trainee_id');
        });
    }

    public function down(): void
    {
        Schema::table('attempts', function (Blueprint $table) {
            $table->dropColumn('simulation_id');
        });
    }
};
