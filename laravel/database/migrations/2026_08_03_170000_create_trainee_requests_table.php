<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * طلبات الانضمام العامّة: زائر يترك بريده في الصفحة الرئيسية، والمشرف
     * يعتمده أو يرفضه. منفصل عن جدول trainees عمداً — الطلب ليس متدرباً بعد،
     * والاعتماد هو ما ينشئ المتدرب ويطلق بريد المهمة الأولى. هذا يبقي مسار
     * التسجيل اليدوي القائم وثابت الدلالة (كل صف في trainees متدرب فعّال).
     *
     * email غير فريد هنا: الرفض ثم إعادة الطلب حالة مشروعة. منع التكرار
     * الحقيقي يتم في الكود (طلب معلّق واحد لكل بريد)، لا بقيد قاعدة يفشل بصمت.
     */
    public function up(): void
    {
        Schema::create('trainee_requests', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('name')->nullable();
            // pending | approved | rejected
            $table->string('status', 12)->default('pending');
            // للتدقيق ولمعدّل الطلبات — لا يُعرض في الواجهة العامة أبداً.
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trainee_requests');
    }
};
