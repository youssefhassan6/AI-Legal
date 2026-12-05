<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * حذف اسم الطلب: النموذج العام يطلب البريد فقط الآن، واسم المتدرب عند
     * الاعتماد يُشتق من الجزء المحلي من البريد (trainees.name إلزامي).
     * Migration منفصلة لا تعديل على المنشئة — DB قيد التشغيل يبقى متزامناً.
     */
    public function up(): void
    {
        Schema::table('trainee_requests', function (Blueprint $table) {
            $table->dropColumn('name');
        });
    }

    public function down(): void
    {
        Schema::table('trainee_requests', function (Blueprint $table) {
            $table->string('name')->nullable()->after('email');
        });
    }
};
