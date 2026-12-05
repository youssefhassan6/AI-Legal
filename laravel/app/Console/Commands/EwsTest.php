<?php

namespace App\Console\Commands;

use App\Services\Ews\EwsClient;
use App\Services\Mailboxes;
use Illuminate\Console\Command;

/**
 * يرسل رسالة اختبار من كل صندوق شخصية عبر EWS/443 إلى عنوان يُعطى في الأمر.
 *
 * نظير sim:mail-test لكن للقناة التي تعمل فعلاً حين تُحجب منافذ SMTP: يطبع
 * نتيجة كل صندوق مع نص خطأ الخادم كما ورد، ولا يلمس جدول outbox_emails. هو
 * أداة التحقق على الخادم قبل تشغيل الحلقة الحقيقية.
 */
class EwsTest extends Command
{
    protected $signature = 'sim:ews-test {email : العنوان الذي تصله رسائل الاختبار}';

    protected $description = 'يرسل رسالة اختبار من كل صندوق عبر EWS للتحقق من الإعداد';

    public function handle(): int
    {
        $to = $this->argument('email');
        $accounts = config('mailboxes.accounts', []);
        $failed = 0;
        $total = 0;

        foreach ($accounts as $address => $account) {
            $ews = Mailboxes::ewsFor($address);
            $this->line("▸ {$address}");

            if (! $ews) {
                $this->warn('  تخطٍّ: لا اعتماد EWS — اضبط MAILBOX_*_PASSWORD في .env');
                $failed++;
                $total++;

                continue;
            }

            $total++;
            try {
                $client = new EwsClient($ews['endpoint'], $ews['username'], $ews['password'], $ews['verify']);
                $client->sendMessage(
                    "اختبار EWS — {$address}",
                    '<html><body dir="rtl"><p>رسالة اختبار من صندوق ' . e($address)
                        . ' عبر EWS. وصولها يعني أن الإرسال فوق 443 سليم.</p></body></html>',
                    $to,
                );
                $this->info('  تم الإرسال');
            } catch (\Throwable $e) {
                $this->error('  فشل: ' . $e->getMessage());
                $failed++;
            }
        }

        $this->newLine();
        $this->line($failed === 0
            ? "كل الصناديق نجحت ({$total}/{$total}) — تحقّق من صندوق {$to}"
            : "فشل {$failed} من {$total}");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
