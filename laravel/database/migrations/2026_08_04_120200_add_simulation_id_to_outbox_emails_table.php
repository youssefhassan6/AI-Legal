<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * المحاكاة التي جاءت منها هذه الرسالة.
 *
 * صف الـ outbox لقطةٌ من المحتوى بحكم تصميمه (يحمل نصّه ومرفقاته)، فليكن حاملاً
 * لمحاكاته أيضاً: مسار الإرسال يعيد حلّ النص قبيل الإرسال ولا يجوز أن يعتمد في
 * ذلك على صف المتدرب.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox_emails', function (Blueprint $table) {
            $table->string('simulation_id')->default('builtin')->after('trainee_id');
        });
    }

    public function down(): void
    {
        Schema::table('outbox_emails', function (Blueprint $table) {
            $table->dropColumn('simulation_id');
        });
    }
};
