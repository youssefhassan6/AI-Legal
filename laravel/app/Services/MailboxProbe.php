<?php

namespace App\Services;

use App\Services\Ews\EwsClient;
use Webklex\PHPIMAP\ClientManager;

/**
 * فحص اتصال صندوق: هل يعمل فعلاً بهذه الاعتمادات؟
 *
 * وُجد لأن العطل هنا صامت بطبيعته. صندوق بكلمة مرور خاطئة لا يُصدر خطأً يراه
 * أحد: الإرسال يفشل في الطابور فيُعاد الصف لمحاولة قادمة، والاستقصاء يسقط في
 * سجلٍّ لا يقرؤه المشرف — وتظهر النتيجة بعد يومين على شكل متدرب لم يصله شيء.
 * الفحص يجعل السؤال قابلاً للطرح قبل ربط الشخصية بالصندوق.
 *
 * يُفحص ما تستعمله آلية النقل الفعّالة فقط: فحص IMAP على خادم يعمل بـ EWS
 * يُفشل صندوقاً سليماً على بروتوكول لا يستعمله أحد.
 *
 * المهلات قصيرة عمداً: هذا نداء متزامن من اللوحة، ومضيف خاطئ يعلّق الطلب حتى
 * مهلة PHP إن تُرك الأمر للافتراضيات.
 */
class MailboxProbe
{
    public const TIMEOUT = 8;

    /**
     * @return array{ok:bool, checks:array<string,array{ok:bool,error:?string}>}
     */
    public function run(array $account): array
    {
        $checks = Mailboxes::transport() === 'ews'
            ? ['ews' => $this->attempt(fn () => $this->ews($account))]
            : [
                'smtp' => $this->attempt(fn () => $this->smtp($account)),
                'imap' => $this->attempt(fn () => $this->imap($account)),
            ];

        return [
            // "يعمل" تعني كل قناة يحتاجها النقل الفعّال. صندوق يرسل ولا يستقبل
            // يبتلع ردود المتدرب بصمت، وهو أسوأ من صندوق لا يعمل أصلاً لأنه
            // يبدو سليماً في اللوحة.
            'ok' => ! collect($checks)->contains(fn ($check) => ! $check['ok']),
            'checks' => $checks,
        ];
    }

    /** @return array{ok:bool,error:?string} */
    private function attempt(callable $check): array
    {
        try {
            $check();

            return ['ok' => true, 'error' => null];
        } catch (\Throwable $e) {
            // رسالة المزوّد كما هي: "535 Authentication failed" أرشد للمشرف من
            // أي صياغة عربية عامة، وهي لا تصل أحداً غير المشرف.
            return ['ok' => false, 'error' => $this->trim($e->getMessage())];
        }
    }

    private function smtp(array $account): void
    {
        $host = $account['smtp']['host'] ?? null;
        $port = (int) ($account['smtp']['port'] ?? 587);

        if (! $host) {
            throw new \RuntimeException('لا يوجد مضيف SMTP لهذا الصندوق.');
        }

        // اتصال حقيقي ومصادقة حقيقية: EsmtpTransport::start() يفتح الجلسة
        // ويرسل EHLO ثم AUTH. أي فحص أخف (فتح المقبس وحده) يمر بكلمة مرور
        // خاطئة، وهي أكثر الأعطال شيوعاً هنا.
        $transport = new \Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport(
            $host,
            $port,
            $port === 465,
        );

        $transport->setUsername((string) ($account['imap']['username'] ?? $account['address']));
        $transport->setPassword((string) ($account['imap']['password'] ?? ''));

        // المهلة على المقبس لا على النقل: `setTimeout` موجودة على SocketStream
        // وحدها، لا على AbstractStream — ونداؤها على النوع المجرَّد خطأ قاتل
        // وقت التشغيل لا وقت التحليل. الفحص بـ instanceof يبقي الأمر سليماً
        // لو غيّرت Symyfony نوع المجرى.
        $stream = $transport->getStream();

        if ($stream instanceof \Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream) {
            $stream->setTimeout(self::TIMEOUT);
        }

        $transport->start();
        $transport->stop();
    }

    private function imap(array $account): void
    {
        $imap = $account['imap'] ?? [];

        if (empty($imap['host'])) {
            throw new \RuntimeException('لا يوجد مضيف IMAP لهذا الصندوق.');
        }

        $client = (new ClientManager())->make([
            'host' => $imap['host'],
            'port' => (int) $imap['port'],
            'encryption' => $imap['encryption'] ?? 'ssl',
            'validate_cert' => $imap['validate_cert'] ?? true,
            'username' => $imap['username'],
            'password' => $imap['password'],
            'protocol' => 'imap',
            'timeout' => self::TIMEOUT,
        ]);

        $client->connect();

        // الاتصال وحده لا يكفي: خادمٌ يقبل الدخول وقد لا يعطي INBOX لصندوق
        // مشترك سيّئ الصلاحيات، والاستقصاء يقرأ INBOX لا غير.
        $client->getFolder('INBOX');
        $client->disconnect();
    }

    private function ews(array $account): void
    {
        $ews = Mailboxes::ewsFor($account['address'] ?? '');

        if (! $ews) {
            throw new \RuntimeException('إعداد EWS غير مكتمل لهذا الصندوق.');
        }

        // أخف نداء ذي معنى: قراءة وارد منذ اللحظة. يثبت النقطة والاعتماد
        // والصلاحية على الصندوق دفعةً واحدة، ولا يعيد رسائل تقريباً.
        (new EwsClient(
            $ews['endpoint'], $ews['username'], $ews['password'],
            $ews['verify'] ?? false, null, self::TIMEOUT,
        ))->fetchInbox(null, now());
    }

    private function trim(string $message): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $message));

        return mb_strlen($message) > 300 ? mb_substr($message, 0, 300) . '…' : $message;
    }
}
