<?php

namespace App\Services\Ews;

use RuntimeException;

/**
 * رسائل NTLM (النوع 1 والنوع 3) مبنيةً في PHP، بلا اعتماد على libcurl.
 *
 * لماذا لا CURLAUTH_NTLM: curl جعل NTLM اختيارياً وقت البناء منذ 8.20.0،
 * فصارت توزيعات كثيرة تشحن بلا دعمه أصلاً، وأعلن حذفه من libcurl في سبتمبر
 * 2026. أي أن قناة البريد الوحيدة العاملة عندنا — EWS فوق 443 — كانت معلّقة
 * بميزة لها تاريخ انتهاء معلن. جهاز التطوير سبق الخادمَ إلى ذلك بالفعل:
 * curl 8.21.0 عليه بلا NTLM، فلا إرسال محلياً بأي إعداد.
 *
 * وسقوطها لا يشبه سببها: `curl_setopt_array` تتوقف عند أول خيار يفشل ولا
 * تطبّق ما بعده. CURLOPT_HTTPAUTH أول القائمة، فحين يُرفض لا تُضبط
 * CURLOPT_SSL_VERIFYPEER بعده، ويظهر العطل خطأً في الشهادة:
 * "unable to get local issuer certificate" — ساعةٌ تضيع في شهادة سليمة.
 *
 * هنا NTLMv2 وحدها (لا NTLMv1، ولا توقيع/ختم الجلسة): مصادقة HTTP لا تحتاج
 * غيرها، وكل ما عداها سطحُ شفرةٍ بلا مستعمل.
 *
 * المرجع: MS-NLMP. متجهات الاختبار في NtlmTest مأخوذة من القسم 4.2.4 منه.
 */
final class Ntlm
{
    private const SIGNATURE = "NTLMSSP\0";

    private const NEGOTIATE_UNICODE = 0x00000001;
    private const REQUEST_TARGET = 0x00000004;
    private const NEGOTIATE_NTLM = 0x00000200;
    private const NEGOTIATE_ALWAYS_SIGN = 0x00008000;
    private const NEGOTIATE_EXTENDED_SESSIONSECURITY = 0x00080000;

    /**
     * الرايات المعلنة في الرسالتين.
     *
     * بلا NEGOTIATE_KEY_EXCH ولا SIGN/SEAL عمداً: تبادل مفتاح الجلسة يلزم من
     * يوقّع الرسائل بعد المصادقة، ونحن لا نفعل — إعلانه يوجب حقل
     * EncryptedRandomSessionKey ويستدعي MIC، وكلاهما شفرةٌ تُكتب لتُهمل.
     */
    private const FLAGS = self::NEGOTIATE_UNICODE
        | self::REQUEST_TARGET
        | self::NEGOTIATE_NTLM
        | self::NEGOTIATE_ALWAYS_SIGN
        | self::NEGOTIATE_EXTENDED_SESSIONSECURITY;

    /** الفرق بين مبدأ FILETIME (1601-01-01) ومبدأ Unix، بالثواني. */
    private const FILETIME_EPOCH_DELTA = 11644473600;

    /** رسالة النوع 1 مرمَّزة base64 — لا تحمل اسماً ولا كلمة مرور. */
    public static function negotiate(): string
    {
        return base64_encode(
            self::SIGNATURE
            . pack('V', 1)
            . pack('V', self::FLAGS)
            // النطاق ومحطة العمل فارغان: الخادم لا يحتاجهما في هذه المرحلة،
            // وإرسال اسم المضيف يسرّب طوبولوجيا الشبكة بلا مقابل.
            . pack('vvV', 0, 0, 32)
            . pack('vvV', 0, 0, 32)
        );
    }

    /**
     * يقرأ تحدي النوع 2 القادم في ترويسة WWW-Authenticate.
     *
     * @return array{challenge:string,target_info:string}
     */
    public static function parseChallenge(string $token): array
    {
        $raw = base64_decode(trim($token), true);

        if ($raw === false || strlen($raw) < 32 || ! str_starts_with($raw, self::SIGNATURE)) {
            throw new RuntimeException('NTLM: الخادم لم يرسل تحدياً صالحاً من النوع 2');
        }

        // معلومات الهدف اختيارية في البنية لكنها إلزامية لحساب NTLMv2: بدونها
        // يرفض الخادم الرد. غيابها يعني خادماً لا يدعم NTLMv2، فنقولها صراحةً
        // بدل أن نرسل رداً يُرفض بـ 401 بلا تفسير.
        if (strlen($raw) < 48) {
            throw new RuntimeException('NTLM: تحدي الخادم بلا معلومات هدف — NTLMv2 غير مدعوم عليه');
        }

        $field = unpack('vlen/vmax/Voffset', substr($raw, 40, 8));
        $targetInfo = substr($raw, $field['offset'], $field['len']);

        if ($targetInfo === '' || strlen($targetInfo) !== $field['len']) {
            throw new RuntimeException('NTLM: معلومات الهدف مبتورة في تحدي الخادم');
        }

        return ['challenge' => substr($raw, 24, 8), 'target_info' => $targetInfo];
    }

    /**
     * رسالة النوع 3 مرمَّزة base64: رد NTLMv2 على التحدي.
     *
     * $clientChallenge و$timestamp للاختبار وحده — الإنتاج يولّدهما. حقنهما
     * هو ما يجعل متجهات MS-NLMP قابلة للتأكيد أصلاً، إذ الرد دالةٌ فيهما.
     *
     * @param array{challenge:string,target_info:string} $challenge
     */
    public static function authenticate(
        string $username,
        string $password,
        array $challenge,
        ?string $clientChallenge = null,
        ?string $timestamp = null,
    ): string {
        // "DOMAIN\user" يُفصَل؛ وصيغة UPN (khalid@zamakhchary.com) تبقى كما هي
        // بنطاق فارغ — وهي الصيغة التي يصادق بها Exchange عندنا.
        $domain = '';
        if (str_contains($username, '\\')) {
            [$domain, $username] = explode('\\', $username, 2);
        }

        $clientChallenge ??= random_bytes(8);
        $timestamp ??= pack('P', (int) ((time() + self::FILETIME_EPOCH_DELTA) * 10000000));

        // NTOWFv2 = HMAC_MD5(MD4(UTF16(كلمة المرور)), UTF16(اسمٌ بأحرف كبيرة + النطاق))
        // الرفع للأحرف الكبيرة يطال الاسم وحده لا النطاق — هكذا نصّت MS-NLMP،
        // وخلافه يعطي تجزئةً صحيحة الشكل يرفضها الخادم.
        $ntlmHash = hash('md4', self::utf16($password), true);
        $ntowfv2 = hash_hmac(
            'md5', self::utf16(mb_strtoupper($username) . $domain), $ntlmHash, true
        );

        $blob = "\x01\x01\x00\x00"          // نسخة البنية
            . "\x00\x00\x00\x00"            // محجوز
            . $timestamp
            . $clientChallenge
            . "\x00\x00\x00\x00"            // محجوز
            . $challenge['target_info']
            . "\x00\x00\x00\x00";           // محجوز

        $proof = hash_hmac('md5', $challenge['challenge'] . $blob, $ntowfv2, true);

        $nt = $proof . $blob;
        $lm = hash_hmac(
            'md5', $challenge['challenge'] . $clientChallenge, $ntowfv2, true
        ) . $clientChallenge;

        // ترتيب الحمولة حر ما دامت الإزاحات صحيحة؛ الترتيب هنا ترتيب الحقول
        // نفسه ليبقى الحساب قابلاً للقراءة. الترويسة الثابتة 64 بايتاً لأن
        // NEGOTIATE_VERSION غير معلنة.
        $offset = 64;
        $payload = '';
        $fields = '';

        foreach ([$lm, $nt, self::utf16($domain), self::utf16($username), ''] as $part) {
            $fields .= pack('vvV', strlen($part), strlen($part), $offset + strlen($payload));
            $payload .= $part;
        }

        // EncryptedRandomSessionKey: فارغ، لأن KEY_EXCH غير معلنة.
        $fields .= pack('vvV', 0, 0, $offset + strlen($payload));

        return base64_encode(
            self::SIGNATURE . pack('V', 3) . $fields . pack('V', self::FLAGS) . $payload
        );
    }

    private static function utf16(string $value): string
    {
        return mb_convert_encoding($value, 'UTF-16LE', 'UTF-8');
    }
}
