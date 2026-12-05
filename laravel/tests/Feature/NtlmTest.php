<?php

namespace Tests\Feature;

use App\Services\Ews\Ntlm;
use Tests\TestCase;

/**
 * حساب NTLMv2 يطابق متجهات MS-NLMP، ولا يعتمد على دعم libcurl لـ NTLM.
 *
 * الخاصية هنا حسابية بحتة ولذلك تُثبَّت بمتجهات معروفة الجواب من القسم 4.2.4
 * من MS-NLMP: تحدي الخادم وتحدي العميل والوقت كلها ثابتة في المواصفة، فيصير
 * الرد قيمةً واحدة يمكن تأكيدها بلا خادم ولا شبكة.
 *
 * ولهذا وحده تقبل `authenticate` حقن التحدي والوقت: الرد دالةٌ فيهما، وبدون
 * تثبيتهما لا يبقى ما يُقارَن به.
 *
 * الخطأ الذي تحرسه: الرفع للأحرف الكبيرة يطال اسم المستخدم وحده دون النطاق.
 * عكسه يعطي تجزئةً صحيحة الشكل يرفضها الخادم بـ 401 بلا أي تفسير — وهو أسوأ
 * أنواع الأعطال هنا، إذ يبدو ككلمة مرور خاطئة.
 */
class NtlmTest extends TestCase
{
    // MS-NLMP 4.2.4.1: User=User, Domain=Domain, Password=Password
    private const SERVER_CHALLENGE = '0123456789abcdef';
    private const CLIENT_CHALLENGE = 'aaaaaaaaaaaaaaaa';
    private const NTOWFV2 = '0c868a403bfd7a93a3001ef22ef02e3f';
    private const NT_PROOF_STR = '68cd0ab851e51c96aabc927bebef6a1c';

    /** معلومات الهدف كما في 4.2.4.1.3: NetBIOS domain "Domain" وserver "Server". */
    private function targetInfo(): string
    {
        return hex2bin('02000c0044006f006d00610069006e00')   // MsvAvNbDomainName
            . hex2bin('01000c00530065007200760065007200')    // MsvAvNbComputerName
            . hex2bin('00000000');                           // MsvAvEOL
    }

    private function type3(string $username = 'Domain\\User', string $password = 'Password'): string
    {
        return base64_decode(Ntlm::authenticate(
            $username,
            $password,
            ['challenge' => hex2bin(self::SERVER_CHALLENGE), 'target_info' => $this->targetInfo()],
            hex2bin(self::CLIENT_CHALLENGE),
            str_repeat("\x00", 8),   // الوقت صفر، كما في المواصفة
        ));
    }

    public function test_the_ntlmv2_response_matches_the_specification_vector(): void
    {
        $message = $this->type3();

        // NTProofStr أول 16 بايتاً من رد NT، وهو ما يتحقق منه الخادم فعلاً.
        $ntOffset = unpack('V', substr($message, 24, 4))[1];
        $proof = substr($message, $ntOffset, 16);

        $this->assertSame(self::NT_PROOF_STR, bin2hex($proof));
    }

    /** الرفع للأحرف الكبيرة للاسم وحده — النطاق يبقى كما ورد. */
    public function test_the_key_uppercases_the_user_but_not_the_domain(): void
    {
        $ntlmHash = hash('md4', mb_convert_encoding('Password', 'UTF-16LE', 'UTF-8'), true);
        $correct = hash_hmac(
            'md5', mb_convert_encoding('USERDomain', 'UTF-16LE', 'UTF-8'), $ntlmHash, true
        );
        $wrong = hash_hmac(
            'md5', mb_convert_encoding('USERDOMAIN', 'UTF-16LE', 'UTF-8'), $ntlmHash, true
        );

        $this->assertSame(self::NTOWFV2, bin2hex($correct));
        $this->assertNotSame(bin2hex($correct), bin2hex($wrong), 'الفرق حقيقي لا شكلي');
    }

    /** صيغة UPN تمرّ كما هي بنطاق فارغ — وهي صيغة الدخول على Exchange عندنا. */
    public function test_a_upn_login_is_sent_whole_with_an_empty_domain(): void
    {
        $message = $this->type3('khalid@zamakhchary.com');

        $domain = unpack('vlen/vmax/Voffset', substr($message, 28, 8));
        $user = unpack('vlen/vmax/Voffset', substr($message, 36, 8));

        $this->assertSame(0, $domain['len'], 'لا نطاق منفصل في صيغة UPN');
        $this->assertSame(
            'khalid@zamakhchary.com',
            mb_convert_encoding(substr($message, $user['offset'], $user['len']), 'UTF-8', 'UTF-16LE'),
        );
    }

    public function test_a_backslash_login_is_split_into_domain_and_user(): void
    {
        $message = $this->type3('ZAMAKHCHARY\\khalid');

        $domain = unpack('vlen/vmax/Voffset', substr($message, 28, 8));
        $user = unpack('vlen/vmax/Voffset', substr($message, 36, 8));

        $this->assertSame(
            'ZAMAKHCHARY',
            mb_convert_encoding(substr($message, $domain['offset'], $domain['len']), 'UTF-8', 'UTF-16LE'),
        );
        $this->assertSame(
            'khalid',
            mb_convert_encoding(substr($message, $user['offset'], $user['len']), 'UTF-8', 'UTF-16LE'),
        );
    }

    public function test_the_negotiate_message_carries_no_credentials(): void
    {
        $message = base64_decode(Ntlm::negotiate());

        $this->assertStringStartsWith("NTLMSSP\0", $message);
        $this->assertSame(1, unpack('V', substr($message, 8, 4))[1], 'رسالة من النوع 1');
        $this->assertSame(32, strlen($message), 'ترويسة وحدها بلا حمولة');
    }

    /**
     * تحدٍّ بلا معلومات هدف يعني خادماً لا يصلح لـ NTLMv2؛ الرد عليه يُرفض بـ
     * 401 بلا تفسير، فالانفجار هنا أوضح.
     */
    public function test_an_unusable_challenge_is_rejected_with_a_reason(): void
    {
        $this->expectExceptionMessageMatches('/النوع 2|معلومات هدف/u');

        Ntlm::parseChallenge(base64_encode("NTLMSSP\0" . pack('V', 2) . str_repeat("\x00", 20)));
    }
}
