<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * صناديق البريد المضافة من اللوحة.
 *
 * كانت الصناديق الثلاثة معرَّفة في .env وconfig/ حصراً، فإضافة شخصية رابعة
 * كانت تعني تحرير ملفين على الخادم وإعادة نشر — وهو ما لا يستطيعه مشرف
 * المحتوى، وهو صاحب الحاجة. الصناديق المعرَّفة في البيئة تبقى كما هي: هذا
 * الجدول يضيف إليها ولا يحل محلها، فترحيلٌ لثلاثة صناديق تعمل لا يشتري شيئاً
 * ويخاطر بتوقف بريد قائم.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mailboxes', function (Blueprint $table) {
            $table->id();
            $table->string('address')->unique();
            $table->string('username')->nullable();
            // مشفَّرة بمفتاح التطبيق (cast: encrypted). النص الصريح لا يخرج من
            // النموذج أبداً — لا في رد API ولا في سجل.
            $table->text('password');

            // المضيفات اختيارية: الفارغ يرث افتراضيات البيئة، فالحالة الشائعة
            // (خادم واحد لكل الصناديق) تحتاج عنواناً وكلمة مرور فقط.
            $table->string('smtp_host')->nullable();
            $table->unsignedSmallInteger('smtp_port')->nullable();
            $table->string('imap_host')->nullable();
            $table->unsignedSmallInteger('imap_port')->nullable();
            $table->string('ews_endpoint')->nullable();

            $table->boolean('active')->default(true);

            // نتيجة آخر فحص اتصال: الغرض منها أن يرى المشرف "يعمل/لا يعمل"
            // قبل أن يربط شخصية بصندوق، لا أن يكتشف العطل من ردٍّ لم يصل.
            $table->timestamp('last_checked_at')->nullable();
            $table->boolean('last_check_ok')->nullable();
            $table->text('last_check_error')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mailboxes');
    }
};
