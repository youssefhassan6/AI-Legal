<?php

namespace App\Console\Commands;

use App\Services\Mailboxes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * يرسل رسالة اختبار واحدة من كل صندوق شخصية إلى عنوان يُعطى في الأمر.
 *
 * وُجد لأن فشل البريد هنا له ثلاثة أسباب متطابقة الأعراض — منفذ محجوب، كلمة
 * مرور خاطئة، وحساب لا يملك حق الإرسال باسم عنوانه — وكلها تظهر في الطابور
 * كصف عالق بلا تفسير. هذا الأمر يفصلها: يطبع نتيجة كل صندوق على حدة مع نص
 * الخطأ كما جاء من الخادم، ولا يلمس جدول outbox_emails إطلاقاً.
 *
 * يتجاوز MAIL_MAILER عمداً: الغرض اختبار صناديق الشخصيات نفسها، ويجب أن يعمل
 * قبل تحويل النظام إلى الإرسال الحقيقي لا بعده.
 */
class MailTest extends Command
{
    protected $signature = 'sim:mail-test {email : العنوان الذي تصله رسائل الاختبار}';

    protected $description = 'يرسل رسالة اختبار من كل صندوق شخصية للتحقق من إعدادات SMTP';

    public function handle(): int
    {
        $to = $this->argument('email');
        $accounts = config('mailboxes.accounts', []);

        if ($accounts === []) {
            $this->error('لا توجد صناديق معرَّفة في config/mailboxes.php.');

            return self::FAILURE;
        }

        $this->line("إرسال رسالة اختبار من كل صندوق إلى {$to}");
        $this->newLine();

        $failed = 0;

        foreach ($accounts as $address => $account) {
            $mailer = $account['mailer'];
            $host = config("mail.mailers.{$mailer}.host");
            $port = config("mail.mailers.{$mailer}.port");
            $hasPassword = (string) config("mail.mailers.{$mailer}.password") !== '';

            $this->line("▸ {$address}  ({$mailer} @ {$host}:{$port})");

            if (! $hasPassword) {
                $this->warn('  تخطٍّ: لا كلمة مرور — اضبط MAILBOX_*_PASSWORD في .env');
                $failed++;

                continue;
            }

            try {
                Mail::mailer($mailer)->raw(
                    "رسالة اختبار من صندوق {$address}.\n\n"
                    ."إن وصلتك هذه الرسالة فإعدادات SMTP لهذا الصندوق سليمة،\n"
                    ."والحساب يملك حق الإرسال باسم عنوانه.\n\n"
                    .'-- AI Legal Simulation',
                    fn ($message) => $message
                        ->to($to)
                        ->from($address)
                        ->subject("اختبار الإرسال — {$address}")
                );

                $this->info('  تم الإرسال');
            } catch (\Throwable $e) {
                // نص الخادم كما ورد: هو ما يفرّق بين رفض المصادقة ورفض الانتحال.
                $this->error('  فشل: '.$e->getMessage());
                $failed++;
            }
        }

        $this->newLine();
        $total = count($accounts);
        $this->line($failed === 0
            ? "كل الصناديق نجحت ({$total}/{$total}) — تحقّق من صندوق {$to}"
            : 'فشل '.$failed." من {$total}");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
