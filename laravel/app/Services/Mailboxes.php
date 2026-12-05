<?php

namespace App\Services;

use App\Models\Mailbox;
use Illuminate\Support\Facades\Schema;

/**
 * نقطة البحث الوحيدة عن صندوق شخصية بعنوانه.
 *
 * الغرض منها أن يرى الإرسال والاستقبال نفس الخريطة: لو قرأ كل طرف الإعدادات
 * بنفسه لأمكن أن ترسل الرسالة من صندوق ويُستقصى الرد في صندوق آخر — وهو عطل
 * صامت تماماً، إذ لا يظهر إلا كردود لا تصل أبداً.
 *
 * للخريطة مصدران: config/mailboxes.php (صناديق البيئة) وجدول mailboxes
 * (صناديق يضيفها المشرف). يُدمجان هنا وهنا فقط، فيبقى لبقية النظام مصدر واحد.
 */
class Mailboxes
{
    /**
     * كل الصناديق مفهرسةً بالعنوان: صناديق البيئة أولاً، وصناديق اللوحة فوقها.
     *
     * لا تخزين مؤقت متعمَّد. الجدول عشرات الصفوف على الأكثر، والنداءات كلها في
     * مسارات إدارية أو في دورة كل 15 ثانية؛ أما ذاكرةٌ ساكنة (static) فتبقى
     * حيّة بين الاختبارات في العملية الواحدة، فتُخفي صندوقاً أُضيف للتوّ أو
     * تُبقي محذوفاً — عطلٌ يظهر في الإنتاج على شكل "أضفته ولا يعمل".
     */
    public static function all(): array
    {
        $accounts = config('mailboxes.accounts', []);

        // الجدول قد لا يكون موجوداً بعد: `artisan migrate` نفسه يُقلع التطبيق،
        // وأي استعلام هنا قبل الترحيل يُفشل الأمر الذي ينشئ الجدول.
        if (! Schema::hasTable('mailboxes')) {
            return $accounts;
        }

        foreach (Mailbox::where('active', true)->get() as $mailbox) {
            // صندوق اللوحة يعلو صندوق البيئة عند تطابق العنوان: هو الأحدث،
            // وهو الذي يستطيع المشرف إصلاحه بنفسه حين يتغير الاعتماد.
            $accounts[$mailbox->address] = $mailbox->toAccount();
        }

        return $accounts;
    }

    /**
     * يُطبِّع العنوان قبل البحث: الـ Agent يكتب "Abdullah@zamakhchary.com"
     * بينما مفاتيح الخريطة صغيرة الحروف، والجزء المحلي في البريد غير حساس
     * لحالة الأحرف عملياً عند كل مزوّد نستهدفه.
     */
    public static function find(?string $address): ?array
    {
        $address = strtolower(trim((string) $address));

        if ($address === '') {
            return null;
        }

        // فهرسة مباشرة لا config("...{$address}"): النقطة في اسم النطاق تُفسَّر
        // كفاصل مسار في تدوين Laravel، فيتحول khalid@zamakhchary.com إلى
        // مسار داخل "zamakhchary" ويعود البحث فارغاً دائماً.
        return self::all()[$address] ?? null;
    }

    /**
     * اسم المرسِل (mailer) الخاص بهذا العنوان، أو null ليستخدم المتصل
     * المرسِل الافتراضي — عنوان غير معرَّف يجب ألا يوقف الطابور.
     */
    public static function mailerFor(?string $address): ?string
    {
        $account = self::find($address);
        $mailer = $account['mailer'] ?? null;

        if (! $mailer) {
            return null;
        }

        // صندوق اللوحة لا يوجد له مرسِل في mail.php — الملف ثابت لا يعرف
        // صفوف قاعدة البيانات — فيُسجَّل عند أول طلب. التسجيل هنا لا في مزوّد
        // خدمة: مزوّدٌ يقرأ الجدول عند كل إقلاع يستعلم في كل أمر artisan
        // وكل طلب، بما فيها ما يجري قبل وجود الجدول أصلاً.
        if (($account['source'] ?? 'env') === 'db' && ! config("mail.mailers.{$mailer}")) {
            config(["mail.mailers.{$mailer}" => self::mailerConfig($account)]);
        }

        // مرسِل مذكور في mailboxes.php لكنه غير معرَّف في mail.php يعني إعداداً
        // ناقصاً؛ الرجوع للافتراضي أسلم من استثناء يُفشل الإرسال بالكامل.
        return config("mail.mailers.{$mailer}") ? $mailer : null;
    }

    /**
     * إعداد مرسِل SMTP لصندوق من الجدول، بنفس مفاتيح mail.php.
     *
     * @return array<string,mixed>
     */
    public static function mailerConfig(array $account): array
    {
        return [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'host' => $account['smtp']['host'] ?? null,
            'port' => $account['smtp']['port'] ?? 587,
            'username' => $account['imap']['username'] ?? $account['address'],
            'password' => $account['imap']['password'] ?? '',
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ];
    }

    /**
     * الصناديق الجاهزة للاستقصاء فقط. المعيار يتبع آلية النقل: SMTP يحتاج مضيف
     * IMAP واسم مستخدم؛ EWS يحتاج نقطة نهاية واسم مستخدم وكلمة مرور. يبقى صندوق
     * غير مضبوط متجاهَلاً بلا خطأ، ولا يمنع صندوقٌ ناقصٌ استقصاءَ رفاقه.
     */
    public static function pollable(): array
    {
        $ews = self::transport() === 'ews';

        return array_values(array_filter(
            self::all(),
            fn ($account) => $ews
                ? ! empty($account['ews']['endpoint']) && ! empty($account['ews']['username']) && ! empty($account['ews']['password'])
                : ! empty($account['imap']['host']) && ! empty($account['imap']['username'])
        ));
    }

    /**
     * آلية النقل الفعّالة: smtp أو ews. تُقرأ في مكان واحد فيرى الإرسال
     * والاستقبال القرار نفسه.
     */
    public static function transport(): string
    {
        return config('mailboxes.transport', 'smtp') === 'ews' ? 'ews' : 'smtp';
    }

    /**
     * إعداد EWS لهذا العنوان إن كان مكتملاً (نقطة نهاية + اسم مستخدم + كلمة
     * مرور)، وإلا null — عنوان بلا اعتماد EWS يجب ألا يُفشل الطابور.
     *
     * @return array{endpoint:string,username:string,password:string,verify:bool}|null
     */
    public static function ewsFor(?string $address): ?array
    {
        $ews = self::find($address)['ews'] ?? null;

        if (! $ews || empty($ews['endpoint']) || empty($ews['username']) || empty($ews['password'])) {
            return null;
        }

        return $ews;
    }
}
