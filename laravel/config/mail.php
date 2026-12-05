<?php

/*
 * مفتاح موجود بقيمة فارغة ليس مفتاحاً مضبوطاً: `env('K', $default)` لا يعيد
 * البديل إلا إن غاب المفتاح تماماً، بينما `K=` في .env تعطي "". ومفاتيح
 * MAILBOX_*_SMTP_* كلها مكتوبة فارغة في .env.example، فلولا هذا لصار مضيف
 * كل شخصية "" بدل أن يرث MAIL_HOST. نظيره في config/mailboxes.php.
 */
$mailbox_env = function (string $key, $fallback = null) {
    $value = env($key);

    return ($value === null || $value === '') ? $fallback : $value;
};

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        /*
         * مرسِل لكل شخصية. الاسم هنا يطابق حقل `mailer` في config/mailboxes.php،
         * و`SimulationEngine::dispatchDue()` يختاره بحسب عنوان الصف في الطابور.
         *
         * كل واحد يرث MAIL_HOST/MAIL_PORT/MAIL_SCHEME ما لم يُصرَّح بغيره: خادم
         * Exchange واحد بثلاثة حسابات هو الحالة الشائعة، وتبقى الخوادم المنفصلة
         * ممكنة بضبط MAILBOX_*_SMTP_HOST. المصادقة وحدها إلزامية لكل صندوق —
         * الإرسال من عنوان لا يملك الاتصال حقّ انتحاله يسقط في SPF/DKIM.
         */
        'khalid' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'host' => $mailbox_env('MAILBOX_KHALID_SMTP_HOST', $mailbox_env('MAIL_HOST', '127.0.0.1')),
            'port' => $mailbox_env('MAILBOX_KHALID_SMTP_PORT', $mailbox_env('MAIL_PORT', 587)),
            'username' => $mailbox_env('MAILBOX_KHALID_USER', $mailbox_env('MAILBOX_KHALID_ADDRESS')),
            'password' => env('MAILBOX_KHALID_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'abdullah' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'host' => $mailbox_env('MAILBOX_ABDULLAH_SMTP_HOST', $mailbox_env('MAIL_HOST', '127.0.0.1')),
            'port' => $mailbox_env('MAILBOX_ABDULLAH_SMTP_PORT', $mailbox_env('MAIL_PORT', 587)),
            'username' => $mailbox_env('MAILBOX_ABDULLAH_USER', $mailbox_env('MAILBOX_ABDULLAH_ADDRESS')),
            'password' => env('MAILBOX_ABDULLAH_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'fahad' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'host' => $mailbox_env('MAILBOX_FAHAD_SMTP_HOST', $mailbox_env('MAIL_HOST', '127.0.0.1')),
            'port' => $mailbox_env('MAILBOX_FAHAD_SMTP_PORT', $mailbox_env('MAIL_PORT', 587)),
            'username' => $mailbox_env('MAILBOX_FAHAD_USER', $mailbox_env('MAILBOX_FAHAD_ADDRESS')),
            'password' => env('MAILBOX_FAHAD_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],

];
