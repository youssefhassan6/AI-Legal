<?php

/*
|--------------------------------------------------------------------------
| صناديق الشخصيات — Per-character mailboxes
|--------------------------------------------------------------------------
|
| كل شخصية ترسل من صندوقها الخاص وتستقبل ردود المتدرب فيه. قبل ذلك كان
| هناك صندوق واحد: `CharacterEmail` يبني الترويسة من `mail.from.address`
| ويكتفي باسم العرض للتمييز، فيرى المتدرب ثلاثة أسماء من عنوان واحد.
|
| مفتاح الخريطة هو عنوان البريد نفسه — وليس مفتاح الشخصية — لأن هوية
| الشخصيات يملكها الـ Agent في data/characters.json، ولا يجوز تكرارها هنا.
| Laravel يملك النقل (SMTP/IMAP) فقط، ويبحث عنه بالعنوان الذي يرسله الـ Agent
| في mission.email.from. عنوان غير معرَّف هنا يرجع إلى المرسِل الافتراضي بدل
| أن يفشل الإرسال — إضافة شخصية رابعة في الـ Agent يجب ألا توقف الطابور.
|
| العناوين الافتراضية أدناه تطابق data/characters.json. تُضبط كلمات المرور في
| .env حصراً — لا تُكتب أبداً في هذا الملف ولا في .env.example.
|
| المضيف والمنفذ يرثان MAIL_HOST/IMAP_HOST ما لم يُصرَّح بغيرهما، فيعمل الترتيبان
| معاً: خادم واحد بثلاثة حسابات (الحالة الشائعة)، أو ثلاثة خوادم منفصلة.
| زوج اعتماد واحد لكل صندوق: فصل اعتماد SMTP عن IMAP لنفس الصندوق حالة نادرة
| لا تستحق مضاعفة سطوح الإعداد — الإعداد الذي لا يُقرأ هو الإعداد الذي يُخطئ.
*/

/*
 * مفتاح موجود بقيمة فارغة ليس مفتاحاً مضبوطاً. `env('K', $default)` لا يعيد
 * البديل إلا إن كان المفتاح غائباً تماماً، بينما `K=` في .env تعطي "" —
 * فتصير صناديق الشخصيات بمضيف واسم مستخدم فارغين، ويسقط الاستقصاء بصمت
 * لأن الشرط في Mailboxes::pollable() يفشل بلا أي خطأ يُطبع. و.env.example
 * يشجّع هذه الحالة تحديداً: كل المفاتيح الاختيارية فيه مكتوبة فارغة.
 */
$env = function (string $key, $fallback = null) {
    $value = env($key);

    return ($value === null || $value === '') ? $fallback : $value;
};

// نقطة نهاية EWS مشتركة: كلها على خادم واحد. تُشتقّ من MAIL_HOST ما لم
// يُصرَّح بها، فلا يُكرَّر اسم المضيف في مفتاحين.
$ewsHost = $env('MAIL_HOST', 'email.zamakhchary.com');
$ewsEndpoint = $env('EWS_ENDPOINT', "https://{$ewsHost}/EWS/Exchange.asmx");
// شهادة Exchange داخلية قد لا تجتاز التحقق؛ الافتراض false لأن هذا هو الواقع
// على هذا الخادم، ويُشدّد بضبط EWS_VALIDATE_CERT=true حيث تصحّ السلسلة.
$ewsVerify = filter_var($env('EWS_VALIDATE_CERT', false), FILTER_VALIDATE_BOOLEAN);

$mailbox = function (string $prefix, string $address, string $mailer) use ($env, $ewsEndpoint, $ewsVerify) {
    $address = strtolower((string) $env("MAILBOX_{$prefix}_ADDRESS", $address));
    $port = (int) $env("MAILBOX_{$prefix}_IMAP_PORT", $env('IMAP_PORT', 993));
    // اسم الدخول يساوي العنوان على Exchange وMicrosoft 365، وينفصل عنه في
    // خوادم أخرى (اسم دخول مستقل أو صندوق مشترك). نفس القيمة تخدم IMAP وEWS.
    $username = (string) $env("MAILBOX_{$prefix}_USER", $address);
    $password = (string) $env("MAILBOX_{$prefix}_PASSWORD", '');

    return [
        'address' => $address,
        'mailer' => $mailer,
        // مصدر الصندوق: صناديق البيئة تُحرَّر على الخادم، وصناديق اللوحة في
        // قاعدة البيانات. اللوحة تعرض الفرق لأن ما لا يُحرَّر منها يجب ألا
        // يبدو قابلاً للتحرير فيها.
        'source' => 'env',
        // مضيف الإرسال مكرَّر هنا مع mail.php عمداً: هذا الملف هو الخريطة التي
        // يقرأها فحص الاتصال، وقراءتُه mail.php كانت ستعني منطقين للعنوان نفسه.
        'smtp' => [
            'host' => $env("MAILBOX_{$prefix}_SMTP_HOST", $env('MAIL_HOST', '127.0.0.1')),
            'port' => (int) $env("MAILBOX_{$prefix}_SMTP_PORT", $env('MAIL_PORT', 587)),
        ],
        'imap' => [
            'host' => $env("MAILBOX_{$prefix}_IMAP_HOST", $env('IMAP_HOST')),
            'port' => $port,
            'username' => $username,
            'password' => $password,
            // مشتقّ من المنفذ لا مضبوط بمفتاح: 143 هو STARTTLS و993 هو SSL
            // ضمناً، ومفتاحٌ ثالث لا يضيف إلا فرصة تناقضه مع المنفذ.
            'encryption' => $port === 143 ? 'starttls' : 'ssl',
            'validate_cert' => filter_var(env('IMAP_VALIDATE_CERT', true), FILTER_VALIDATE_BOOLEAN),
        ],
        // قناة EWS/443 — الوحيدة السالكة حين تُحجب منافذ SMTP/IMAP. اسم الدخول
        // هو الصيغة القصيرة نفسها التي تصادق بها OWA.
        'ews' => [
            'endpoint' => $ewsEndpoint,
            'username' => $username,
            'password' => $password,
            'verify' => $ewsVerify,
        ],
    ];
};

$accounts = [
    $mailbox('KHALID', 'khalid@zamakhchary.com', 'khalid'),
    $mailbox('ABDULLAH', 'abdullah@zamakhchary.com', 'abdullah'),
    $mailbox('FAHAD', 'fahad@zamakhchary.com', 'fahad'),
];

return [
    // آلية النقل: smtp (الافتراضي) أو ews. لا تُبدَّل إلا حيث تُحجب منافذ
    // SMTP/IMAP ويُتاح 443 فقط — وهو حال خادم zamakhchary.
    'transport' => strtolower((string) $env('MAIL_TRANSPORT', 'smtp')),
    'accounts' => array_column($accounts, null, 'address'),

    /*
     * ما يرثه صندوق مضاف من اللوحة حين يترك المشرف المضيف فارغاً. مُصرَّح به
     * هنا لا مقروءاً من env في النموذج: قراءة env خارج ملفات config تسقط تماماً
     * مع `config:cache` — وهو ما يفعله deploy.sh في كل نشر، فيصير الصندوق بلا
     * مضيف في الإنتاج وحده بينما يعمل محلياً.
     */
    'defaults' => [
        'smtp_host' => $env('MAIL_HOST', '127.0.0.1'),
        'smtp_port' => (int) $env('MAIL_PORT', 587),
        'imap_host' => $env('IMAP_HOST'),
        'imap_port' => (int) $env('IMAP_PORT', 993),
        'imap_validate_cert' => filter_var(env('IMAP_VALIDATE_CERT', true), FILTER_VALIDATE_BOOLEAN),
        'ews_endpoint' => $ewsEndpoint,
        'ews_verify' => $ewsVerify,
    ],
];
