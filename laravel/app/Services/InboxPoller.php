<?php

namespace App\Services;

use App\Models\ProcessedMessage;
use App\Models\Trainee;
use App\Services\Ews\EwsClient;
use Illuminate\Support\Facades\Log;
use Webklex\PHPIMAP\ClientManager;

class InboxPoller
{
    private const REPLY_MARKERS = [
        '/^On .{5,150} wrote:\s*$/u',
        '/^في .{5,150} كتب.{0,20}:\s*$/u',
        '/^-{2,}\s*Original Message\s*-{2,}/iu',
        '/^_{5,}\s*$/u',
        '/^From:\s?.+/iu',
        '/^من:\s?.+/u',
    ];

    // Gmail/Outlook قد يكسران سطر إسناد الاقتباس "On ... wrote:" على سطرين
    // عندما يطول الاسم أو التاريخ — فلا يطابق أي من هذين السطرين REPLY_MARKERS
    // بمفرده. نطابق بداية السطر مع نهاية السطر الذي يليه معاً.
    private const REPLY_HEADER_STARTS = ['/^On \S.{3,150}$/u', '/^في \S.{3,150}$/u'];
    private const REPLY_HEADER_ENDS = ['/^wrote:\s*$/u', '/^كتب.{0,20}:\s*$/u'];

    public function __construct(private SimulationEngine $engine)
    {
    }

    /**
     * صندوق واحد مضبوط على الأقل. يشمل صناديق الشخصيات والصندوق المشترك
     * القديم (services.imap) — النشر الذي لم ينتقل بعد إلى الصناديق الثلاثة
     * يجب أن يستمر في استقبال الردود لا أن يتوقف بصمت.
     */
    public static function configured(): bool
    {
        return self::accounts() !== [];
    }

    /**
     * الصناديق المراد استقصاؤها. صناديق الشخصيات أولاً؛ فإن لم يُضبط أيٌّ منها
     * رجعنا للصندوق المشترك الواحد بإعداداته السابقة.
     */
    private static function accounts(): array
    {
        $accounts = Mailboxes::pollable();

        if ($accounts !== []) {
            return $accounts;
        }

        if (config('services.imap.host') && config('services.imap.username')) {
            return [[
                'address' => (string) config('services.imap.username'),
                'imap' => [
                    'host' => config('services.imap.host'),
                    'port' => (int) config('services.imap.port', 993),
                    'username' => config('services.imap.username'),
                    'password' => config('services.imap.password'),
                    'encryption' => 'ssl',
                    'validate_cert' => true,
                ],
            ]];
        }

        return [];
    }

    /**
     * Gmail يقبل الإرسال من gmail.com وgooglemail.com لنفس الصندوق — نبحث
     * عن كلا الشكلين حتى لا يفوتنا رد وصل بعنوان الإرسال البديل.
     */
    private static function emailVariants(string $email): array
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $domain = strtolower($domain);

        return match ($domain) {
            'gmail.com' => [$email, "{$local}@googlemail.com"],
            'googlemail.com' => [$email, "{$local}@gmail.com"],
            default => [$email],
        };
    }

    /**
     * يقص الاقتباسات وسلاسل الردود السابقة من نص البريد.
     */
    public static function cleanReply(string $text): string
    {
        $rawLines = preg_split('/\r?\n/', $text);
        $strip = fn (string $line) => trim(preg_replace(
            // Gmail العربي يسبق أسطر الاقتباس بعلامات اتجاه خفية (LRM/RLM/embedding)
            '/[\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u',
            '',
            $line
        ));

        $lines = [];

        foreach ($rawLines as $i => $line) {
            $stripped = $strip($line);

            if (str_starts_with($stripped, '>')) {
                break;
            }

            if (self::matchesAny($stripped, self::REPLY_HEADER_STARTS)) {
                $next = isset($rawLines[$i + 1]) ? $strip($rawLines[$i + 1]) : '';

                if (self::matchesAny($next, self::REPLY_HEADER_ENDS)) {
                    break;
                }
            }

            if (self::matchesAny($stripped, self::REPLY_MARKERS)) {
                break;
            }

            $lines[] = $line;
        }

        return trim(implode("\n", $lines));
    }

    /** بذرة قابلة للاستبدال في الاختبار: تبني عميل EWS من إعداد الصندوق. */
    protected function ewsClientFor(array $ews): EwsClient
    {
        return new EwsClient($ews['endpoint'], $ews['username'], $ews['password'], $ews['verify'] ?? false);
    }

    private static function matchesAny(string $subject, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $subject)) {
                return true;
            }
        }

        return false;
    }

    public function poll(): int
    {
        $processed = 0;
        $ews = Mailboxes::transport() === 'ews';

        // صندوق معطَّل (كلمة مرور منتهية، IMAP مقفل) يجب ألا يمنع استقصاء
        // البقية: كل صندوق يُعزل بمفرده ويُسجَّل خطؤه ونكمل.
        foreach (self::accounts() as $account) {
            try {
                $processed += $ews
                    ? $this->pollAccountEws($account)
                    : $this->pollAccount($account);
            } catch (\Throwable $e) {
                $channel = $ews ? 'EWS' : 'IMAP';
                Log::error("{$channel} poll failed for {$account['address']}: {$e->getMessage()}");
            }
        }

        return $processed;
    }

    /**
     * استقصاء صندوق عبر EWS/443 — نظير pollAccount لكن فوق القناة الوحيدة
     * السالكة حين تُحجب منافذ IMAP. يتقاسم مع مسار IMAP نفس منطق الحجز الذرّي
     * (processed_messages) وتنظيف الاقتباس (cleanReply) وشرط تاريخ التسجيل.
     */
    private function pollAccountEws(array $account): int
    {
        $client = $this->ewsClientFor($account['ews']);
        $processed = 0;

        foreach (Trainee::where('completed', false)->get() as $trainee) {
            $messages = [];
            foreach (self::emailVariants($trainee->email) as $address) {
                foreach ($client->fetchInbox($address, $trainee->created_at) as $m) {
                    $messages[] = $m;
                }
            }

            foreach ($messages as $message) {
                $messageId = $message['internet_message_id'] !== ''
                    ? $message['internet_message_id']
                    : 'fallback-' . md5($trainee->email . '|' . ($message['received'] ?? '') . '|' . $message['subject']);

                // الحجز الذرّي نفسه: أول عملية تُدرج المعرّف تفوز بالتقييم.
                $claimed = ProcessedMessage::query()->insertOrIgnore([
                    'message_id' => $messageId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if (! $claimed) {
                    continue;
                }

                // القيد الزمني نفسه: لا نلتقط رسائل سبقت تسجيل المتدرب.
                if ($message['received'] && strtotime($message['received']) < $trainee->created_at->getTimestamp()) {
                    continue;
                }

                try {
                    $body = self::cleanReply($message['body']);
                    $this->engine->processIncoming(
                        $trainee->email, $message['subject'], $body, $account['address']
                    );
                } catch (\Throwable $e) {
                    Log::error("failed processing inbound EWS message: {$e->getMessage()}");
                } finally {
                    $processed++;
                }
            }
        }

        return $processed;
    }

    private function pollAccount(array $account): int
    {
        $client = (new ClientManager())->make([
            'host' => $account['imap']['host'],
            'port' => (int) $account['imap']['port'],
            'encryption' => $account['imap']['encryption'] ?? 'ssl',
            'validate_cert' => $account['imap']['validate_cert'] ?? true,
            'username' => $account['imap']['username'],
            'password' => $account['imap']['password'],
            'protocol' => 'imap',
        ]);

        $client->connect();
        $inbox = $client->getFolder('INBOX');
        $processed = 0;

        // بحث موجّه: رسائل المتدربين النشطين فقط ومن تاريخ تسجيل كل متدرب —
        // لا نمسح صندوق الوارد كاملاً ولا نلمس رسائل الآخرين.
        foreach (Trainee::where('completed', false)->get() as $trainee) {
            // لا نعتمد على علامة "غير مقروء" (قد تتغير خارجياً) —
            // جدول processed_messages هو مانع التكرار الحقيقي.
            $messages = collect();

            foreach (self::emailVariants($trainee->email) as $address) {
                $messages = $messages->merge(
                    $inbox->messages()->from($address)->since($trainee->created_at)->get()
                );
            }

            foreach ($messages as $message) {
                $messageId = (string) $message->getMessageId();

                if ($messageId === '') {
                    $messageId = 'fallback-' . md5(
                        $trainee->email . '|' . $message->getDate() . '|' . $message->getSubject()
                    );
                }

                // حجز ذري: أول عملية تُدرج المعرف تفوز بالمعالجة —
                // يمنع التقييم المكرر عند تزامن الجدولة مع زر السحب اليدوي
                $claimed = ProcessedMessage::query()->insertOrIgnore([
                    'message_id' => $messageId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if (! $claimed) {
                    continue;
                }

                // IMAP SINCE دقته باليوم — نتحقق من التوقيت الفعلي حتى لا نلتقط
                // رسائل سبقت تسجيل المتدرب في نفس اليوم
                $sentAt = $message->getDate()?->toDate();

                if ($sentAt && $sentAt < $trainee->created_at) {
                    continue;
                }

                try {
                    $subject = (string) $message->getSubject();
                    $body = self::cleanReply((string) $message->getTextBody());

                    $this->engine->processIncoming(
                        $trainee->email, $subject, $body, $account['address']
                    );
                } catch (\Throwable $e) {
                    Log::error("failed processing inbound message: {$e->getMessage()}");
                } finally {
                    $message->setFlag('Seen');
                    $processed++;
                }
            }
        }

        return $processed;
    }
}
