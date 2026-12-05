<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * صندوق بريد شخصية، مضاف من اللوحة.
 *
 * يعرض نفسه لبقية النظام بنفس شكل صناديق config/mailboxes.php بالضبط
 * (:method:`toAccount`)، فلا يحتاج الإرسال ولا الاستقصاء أن يعرفا من أين جاء
 * الصندوق. المصدر تفصيلٌ في التخزين لا فرقٌ في السلوك.
 */
class Mailbox extends Model
{
    protected $fillable = [
        'address', 'username', 'password', 'smtp_host', 'smtp_port',
        'imap_host', 'imap_port', 'ews_endpoint', 'active',
    ];

    protected $casts = [
        // مشفَّرة في القرص بمفتاح التطبيق. فقدان APP_KEY يعني فقدان كلمات
        // المرور — وهو مذكور في DEPLOYMENT، لأن استرجاعها إعادةُ إدخال لا فك تشفير.
        'password' => 'encrypted',
        'active' => 'boolean',
        'last_check_ok' => 'boolean',
        'last_checked_at' => 'datetime',
    ];

    /**
     * لا تخرج كلمة المرور في أي تسلسل، مهما نُسي `makeVisible` في مسار جديد.
     * القاعدة نفسها التي تحكم القضية الكاملة: المنع افتراضي لا استثناء يُتذكَّر.
     */
    protected $hidden = ['password'];

    protected static function booted(): void
    {
        static::saving(function (self $mailbox) {
            $mailbox->address = strtolower(trim($mailbox->address));

            // اسم الدخول يساوي العنوان على Exchange وMicrosoft 365، وينفصل عنه
            // في خوادم أخرى. الفارغ يعني "استعمل العنوان" لا "بلا اسم دخول".
            if (! trim((string) $mailbox->username)) {
                $mailbox->username = $mailbox->address;
            }
        });
    }

    /**
     * الشكل الذي تفهمه Mailboxes/InboxPoller/EwsMailer — نفس مفاتيح
     * config/mailboxes.php. الفراغ يرث افتراضيات البيئة: الحالة الشائعة خادم
     * واحد لكل الصناديق، فلا يُطلب من المشرف كتابة المضيف أربع مرات.
     */
    public function toAccount(): array
    {
        $defaults = config('mailboxes.defaults', []);
        $imapPort = (int) ($this->imap_port ?: ($defaults['imap_port'] ?? 993));

        return [
            'address' => $this->address,
            'mailer' => "mbx-{$this->id}",
            'source' => 'db',
            'id' => $this->id,
            'smtp' => [
                'host' => $this->smtp_host ?: ($defaults['smtp_host'] ?? null),
                'port' => (int) ($this->smtp_port ?: ($defaults['smtp_port'] ?? 587)),
            ],
            'imap' => [
                'host' => $this->imap_host ?: ($defaults['imap_host'] ?? null),
                'port' => $imapPort,
                'username' => $this->username,
                'password' => $this->password,
                // مشتقّ من المنفذ لا مضبوط بحقل: 143 هو STARTTLS و993 هو SSL
                // ضمناً — نفس القاعدة المطبَّقة على صناديق البيئة.
                'encryption' => $imapPort === 143 ? 'starttls' : 'ssl',
                'validate_cert' => $defaults['imap_validate_cert'] ?? true,
            ],
            'ews' => [
                'endpoint' => $this->ews_endpoint ?: ($defaults['ews_endpoint'] ?? ''),
                'username' => $this->username,
                'password' => $this->password,
                'verify' => $defaults['ews_verify'] ?? false,
            ],
        ];
    }
}
