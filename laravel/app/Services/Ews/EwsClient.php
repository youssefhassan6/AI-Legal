<?php

namespace App\Services\Ews;

use RuntimeException;

/**
 * أدنى عميل Exchange Web Services (EWS) يكفي لهذه المحاكاة: إرسال رسالة HTML
 * مع مرفقات PDF، واستقصاء صندوق الوارد. لا مكتبة خارجية — SOAP يدوي فوق cURL
 * بمصادقة NTLM المدمجة (CURLAUTH_NTLM).
 *
 * لماذا EWS أصلاً: خادم بريد zamakhchary يحجب منافذ SMTP (587) وIMAP (993)
 * تماماً؛ المنفذ الوحيد المفتوح هو 443 حيث تُجيب EWS. هذا العميل هو ما يجعل
 * الشخصيات الثلاث تُرسل وتستقبل فعلاً عبر ذلك المنفذ الوحيد.
 *
 * الاختبار: يُحقن $poster (دالة تأخذ XML وتعيد نص الرد) فتُختبر بناء الطلب
 * وتحليل الرد دون شبكة. الإنتاج يستخدم cURL.
 */
class EwsClient
{
    /** @var callable(string):string */
    private $poster;

    /** مقبض cURL معاد الاستعمال — يبقي اتصال NTLM حيّاً بين خطوتَي المصافحة. */
    private ?\CurlHandle $handle = null;

    public function __construct(
        private string $endpoint,
        private string $username,
        private string $password,
        private bool $verifyCert = true,
        ?callable $poster = null,
        private int $timeout = 40,
    ) {
        $this->poster = $poster ?? fn (string $xml): string => $this->curlPost($xml);
    }

    private const NS =
        'xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"'
        . ' xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types"'
        . ' xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages"';

    private function envelope(string $body): string
    {
        return '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap:Envelope ' . self::NS . '>'
            . '<soap:Header><t:RequestServerVersion Version="Exchange2013"/></soap:Header>'
            . '<soap:Body>' . $body . '</soap:Body></soap:Envelope>';
    }

    private static function esc(string $v): string
    {
        return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * يرسل رسالة HTML إلى مستلم واحد، مع مرفقات اختيارية.
     *
     * بلا مرفقات: CreateItem واحد بـ SendAndSaveCopy. مع مرفقات: لا يمكن ضمّ
     * ملف في CreateItem مباشرةً، فالتسلسل هو CreateItem(SaveOnly) →
     * CreateAttachment لكل ملف → SendItem — وهو ما تتطلبه EWS وأثبتناه حيّاً.
     *
     * @param array<int,array{name:string,content:string}> $attachments  محتوى ثنائي خام
     */
    public function sendMessage(string $subject, string $htmlBody, string $toEmail, array $attachments = []): void
    {
        $message =
            '<t:Subject>' . self::esc($subject) . '</t:Subject>'
            . '<t:Body BodyType="HTML">' . self::esc($htmlBody) . '</t:Body>'
            . '<t:ToRecipients><t:Mailbox><t:EmailAddress>' . self::esc($toEmail) . '</t:EmailAddress></t:Mailbox></t:ToRecipients>';

        if ($attachments === []) {
            $xml = $this->envelope(
                '<m:CreateItem MessageDisposition="SendAndSaveCopy">'
                . '<m:SavedItemFolderId><t:DistinguishedFolderId Id="sentitems"/></m:SavedItemFolderId>'
                . '<m:Items><t:Message>' . $message . '</t:Message></m:Items></m:CreateItem>'
            );
            $this->checkSuccess($this->post($xml), 'CreateItem(send)');

            return;
        }

        // Step 1: احفظ مسودة للحصول على ItemId.
        $create = $this->post($this->envelope(
            '<m:CreateItem MessageDisposition="SaveOnly">'
            . '<m:SavedItemFolderId><t:DistinguishedFolderId Id="drafts"/></m:SavedItemFolderId>'
            . '<m:Items><t:Message>' . $message . '</t:Message></m:Items></m:CreateItem>'
        ));
        $this->checkSuccess($create, 'CreateItem(draft)');
        if (! preg_match('/<t:ItemId Id="([^"]+)" ChangeKey="([^"]+)"/', $create, $m)) {
            throw new RuntimeException('EWS CreateItem returned no ItemId');
        }
        [$id, $changeKey] = [$m[1], $m[2]];

        // Step 2: أرفق كل ملف؛ كل استجابة تُحدّث ChangeKey للعنصر الجذر.
        foreach ($attachments as $att) {
            $resp = $this->post($this->envelope(
                '<m:CreateAttachment>'
                . '<m:ParentItemId Id="' . $id . '" ChangeKey="' . $changeKey . '"/>'
                . '<m:Attachments><t:FileAttachment>'
                . '<t:Name>' . self::esc($att['name']) . '</t:Name>'
                . '<t:Content>' . base64_encode($att['content']) . '</t:Content>'
                . '</t:FileAttachment></m:Attachments></m:CreateAttachment>'
            ));
            $this->checkSuccess($resp, 'CreateAttachment');
            if (! preg_match('/RootItemId="([^"]+)" RootItemChangeKey="([^"]+)"/', $resp, $mm)) {
                throw new RuntimeException('EWS CreateAttachment returned no RootItemChangeKey');
            }
            [$id, $changeKey] = [$mm[1], $mm[2]];
        }

        // Step 3: أرسل العنصر بأحدث ChangeKey.
        $this->checkSuccess($this->post($this->envelope(
            '<m:SendItem SaveItemToFolder="true">'
            . '<m:ItemIds><t:ItemId Id="' . $id . '" ChangeKey="' . $changeKey . '"/></m:ItemIds>'
            . '<m:SavedItemFolderId><t:DistinguishedFolderId Id="sentitems"/></m:SavedItemFolderId></m:SendItem>'
        ), 'SendItem'), 'SendItem');
    }

    /**
     * يعيد رسائل صندوق الوارد الأحدث من $since، اختيارياً من مُرسِل بعينه، مع
     * نصّها العادي جاهزاً. يجمع FindItem (المعرّفات والبيانات الوصفية) ثم
     * GetItem دفعةً واحدة للأجسام النصية.
     *
     * @return array<int,array{internet_message_id:string,subject:string,from:string,body:string,received:?string}>
     */
    public function fetchInbox(?string $fromEmail, \DateTimeInterface $since): array
    {
        $restriction =
            '<m:Restriction><t:And>'
            . '<t:IsGreaterThanOrEqualTo><t:FieldURI FieldURI="item:DateTimeReceived"/>'
            . '<t:FieldURIOrConstant><t:Constant Value="' . self::esc($since->format('Y-m-d\TH:i:s\Z')) . '"/></t:FieldURIOrConstant>'
            . '</t:IsGreaterThanOrEqualTo>'
            . ($fromEmail
                ? '<t:IsEqualTo><t:FieldURI FieldURI="message:Sender"/>'
                  . '<t:FieldURIOrConstant><t:Constant Value="' . self::esc($fromEmail) . '"/></t:FieldURIOrConstant></t:IsEqualTo>'
                : '')
            . '</t:And></m:Restriction>';

        // من دون مُرسِل محدد لا نحتاج And حول شرط واحد.
        if (! $fromEmail) {
            $restriction =
                '<m:Restriction><t:IsGreaterThanOrEqualTo><t:FieldURI FieldURI="item:DateTimeReceived"/>'
                . '<t:FieldURIOrConstant><t:Constant Value="' . self::esc($since->format('Y-m-d\TH:i:s\Z')) . '"/></t:FieldURIOrConstant>'
                . '</t:IsGreaterThanOrEqualTo></m:Restriction>';
        }

        $find = $this->post($this->envelope(
            '<m:FindItem Traversal="Shallow"><m:ItemShape><t:BaseShape>IdOnly</t:BaseShape>'
            . '<t:AdditionalProperties>'
            . '<t:FieldURI FieldURI="item:Subject"/>'
            . '<t:FieldURI FieldURI="message:InternetMessageId"/>'
            . '<t:FieldURI FieldURI="message:Sender"/>'
            . '<t:FieldURI FieldURI="item:DateTimeReceived"/>'
            . '</t:AdditionalProperties></m:ItemShape>'
            . '<m:IndexedPageItemView MaxEntriesReturned="50" Offset="0" BasePoint="Beginning"/>'
            . $restriction
            . '<m:ParentFolderIds><t:DistinguishedFolderId Id="inbox"/></m:ParentFolderIds></m:FindItem>'
        ));
        $this->checkSuccess($find, 'FindItem');

        $ids = $this->parseFindItem($find);
        if ($ids === []) {
            return [];
        }

        // GetItem مجمّع بنصّ عادي — cleanReply يعمل على النص لا الـ HTML.
        $itemIdsXml = implode('', array_map(
            fn ($x) => '<t:ItemId Id="' . self::esc($x['id']) . '"/>',
            $ids
        ));
        $get = $this->post($this->envelope(
            '<m:GetItem><m:ItemShape><t:BaseShape>IdOnly</t:BaseShape>'
            . '<t:BodyType>Text</t:BodyType>'
            . '<t:AdditionalProperties>'
            . '<t:FieldURI FieldURI="item:Subject"/>'
            . '<t:FieldURI FieldURI="item:Body"/>'
            . '<t:FieldURI FieldURI="message:InternetMessageId"/>'
            . '<t:FieldURI FieldURI="message:Sender"/>'
            . '<t:FieldURI FieldURI="item:DateTimeReceived"/>'
            . '</t:AdditionalProperties></m:ItemShape>'
            . '<m:ItemIds>' . $itemIdsXml . '</m:ItemIds></m:GetItem>'
        ));
        $this->checkSuccess($get, 'GetItem');

        return $this->parseMessages($get);
    }

    /** @return array<int,array{id:string}> */
    private function parseFindItem(string $xml): array
    {
        $doc = $this->dom($xml);
        $out = [];
        foreach ($doc->getElementsByTagNameNS(self::T, 'Message') as $msg) {
            $idEl = $msg->getElementsByTagNameNS(self::T, 'ItemId')->item(0);
            if ($idEl) {
                $out[] = ['id' => $idEl->getAttribute('Id')];
            }
        }

        return $out;
    }

    /** @return array<int,array{internet_message_id:string,subject:string,from:string,body:string,received:?string}> */
    private function parseMessages(string $xml): array
    {
        $doc = $this->dom($xml);
        $out = [];
        foreach ($doc->getElementsByTagNameNS(self::T, 'Message') as $msg) {
            $text = fn (string $tag) => ($el = $msg->getElementsByTagNameNS(self::T, $tag)->item(0)) ? $el->textContent : '';
            // Sender/Mailbox/EmailAddress
            $from = '';
            $sender = $msg->getElementsByTagNameNS(self::T, 'Sender')->item(0);
            if ($sender && ($ea = $sender->getElementsByTagNameNS(self::T, 'EmailAddress')->item(0))) {
                $from = $ea->textContent;
            }
            $imid = $text('InternetMessageId');
            if ($imid === '') {
                continue; // بلا معرّف لا يمكن ضمان عدم التكرار — نتخطّى
            }
            $out[] = [
                'internet_message_id' => $imid,
                'subject' => $text('Subject'),
                'from' => $from,
                'body' => $text('Body'),
                'received' => $text('DateTimeReceived') ?: null,
            ];
        }

        return $out;
    }

    private const T = 'http://schemas.microsoft.com/exchange/services/2006/types';

    private function dom(string $xml): \DOMDocument
    {
        $doc = new \DOMDocument();
        // ردود EWS مضبوطة؛ نعطّل الكيانات الخارجية احترازاً.
        $prev = libxml_use_internal_errors(true);
        $doc->loadXML($xml, LIBXML_NONET);
        libxml_use_internal_errors($prev);

        return $doc;
    }

    private function post(string $xml): string
    {
        return ($this->poster)($xml);
    }

    /** يرفع استثناءً إن لم يحمل الرد ResponseClass="Success". */
    private function checkSuccess(string $resp, string $op): string
    {
        if (str_contains($resp, 'ResponseClass="Success"')) {
            return $resp;
        }

        $reason = 'unknown';
        if (preg_match('/<m:MessageText>(.*?)<\/m:MessageText>/s', $resp, $m)) {
            $reason = trim($m[1]);
        } elseif (preg_match('/<faultstring[^>]*>(.*?)<\/faultstring>/s', $resp, $m)) {
            $reason = trim($m[1]);
        } elseif ($resp === '') {
            $reason = 'empty response (auth or connectivity failure)';
        }

        throw new RuntimeException("EWS {$op} failed: {$reason}");
    }

    /**
     * مصافحة NTLM كاملة ثم الطلب الحقيقي، على اتصال TCP واحد.
     *
     * المصادقة هنا مبنية في PHP (App\Services\Ews\Ntlm) لا بـ CURLAUTH_NTLM:
     * curl جعل NTLM اختيارياً وقت البناء في 8.20.0 وسيحذفه في سبتمبر 2026،
     * وجهاز التطوير عندنا بلا دعمه أصلاً. الشرح الكامل في Ntlm.
     *
     * وحدة الاتصال شرطٌ لا تحسين: NTLM موجّهة بالاتصال لا بالطلب — التحدي
     * والرد يجب أن يمرّا على نفس مقبس TCP، ولهذا يُعاد استعمال نفس المقبض
     * (curl يبقي الاتصال حيّاً) ولا يُغلق بينهما.
     */
    private function curlPost(string $xml): string
    {
        // مقبض واحد لعمر العميل: إغلاقه بين خطوتَي المصافحة يقطع الاتصال
        // فيبدأ الخادم مصادقةً جديدة، وتدور المحاولة أبداً على 401.
        $ch = $this->handle ??= curl_init();

        // الخطوة 1 بجسم فارغ: الخادم سيردّ 401 على أي حال، ورفع الحمولة مرتين
        // يضاعف إرسال مرفقات الـ PDF بلا فائدة.
        [, $headers] = $this->exec($ch, '', 'NTLM ' . Ntlm::negotiate());

        $token = null;
        foreach ($headers as $line) {
            if (preg_match('/^WWW-Authenticate:\s*NTLM\s+(\S+)/i', $line, $m)) {
                $token = $m[1];
                break;
            }
        }

        if ($token === null) {
            // خادم يقدّم Negotiate/NTLM يجب أن يردّ بتحدٍّ. غيابه يعني أننا لا
            // نكلّم EWS أصلاً — وسيطاً أو صفحة خطأ — فنقولها بدل أن نحلل رداً
            // ليس رد EWS.
            throw new RuntimeException(
                'EWS: الخادم لم يردّ بتحدي NTLM — تحقّق من نقطة النهاية'
            );
        }

        [$body, , $code] = $this->exec($ch, $xml, 'NTLM ' . Ntlm::authenticate(
            $this->username, $this->password, Ntlm::parseChallenge($token)
        ));

        if ($code === 401) {
            throw new RuntimeException('EWS authentication failed (HTTP 401)');
        }

        return $body;
    }

    /**
     * طلب POST واحد على المقبض المعطى.
     *
     * @return array{0:string,1:array<int,string>,2:int}  الجسم، الترويسات، رمز الحالة
     */
    private function exec(\CurlHandle $ch, string $body, string $authorization): array
    {
        $headers = [];

        curl_setopt_array($ch, [
            CURLOPT_URL => $this->endpoint,
            CURLOPT_SSL_VERIFYPEER => $this->verifyCert,
            CURLOPT_SSL_VERIFYHOST => $this->verifyCert ? 2 : 0,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Content-Type: text/xml; charset=utf-8',
                'Authorization: ' . $authorization,
                // صريحة لأن الاتصال هو ما يحمل هوية المصادقة هنا.
                'Connection: Keep-Alive',
            ],
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
                $headers[] = $line;

                return strlen($line);
            },
        ]);

        $resp = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);

        if ($errno !== 0) {
            throw new RuntimeException("EWS transport error ({$errno}): {$err}");
        }

        return [(string) $resp, $headers, (int) curl_getinfo($ch, CURLINFO_HTTP_CODE)];
    }

    public function __destruct()
    {
        if ($this->handle instanceof \CurlHandle) {
            curl_close($this->handle);
        }
    }
}
