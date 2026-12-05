<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * كل شخصية صارت ترسل من صندوقها الخاص وتستقبل ردودها فيه، فلم يعد اسم
     * المرسِل وحده كافياً لتوجيه الرسالة. كان `SimulationEngine::fromName()`
     * يقصّ عنوان البريد من "خالد <khalid@zamakhchary.com>" ويرميه، ويُبنى
     * الترويسة دائماً من `mail.from.address` — أي عنوان واحد لثلاث شخصيات.
     *
     * nullable عن قصد: صفوف الطابور التي أُنشئت قبل هذه الهجرة ليس لها عنوان،
     * وإسقاطها أو تخمين عنوان لها يعني رسائل ضائعة أو منسوبة لشخصية خاطئة.
     * `CharacterEmail` يرجع إلى العنوان الافتراضي حين تكون القيمة فارغة.
     */
    public function up(): void
    {
        Schema::table('outbox_emails', function (Blueprint $table) {
            $table->string('from_email')->nullable()->after('from_name');
        });
    }

    public function down(): void
    {
        Schema::table('outbox_emails', function (Blueprint $table) {
            $table->dropColumn('from_email');
        });
    }
};
