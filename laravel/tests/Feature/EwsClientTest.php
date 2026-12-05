<?php

namespace Tests\Feature;

use App\Services\Ews\EwsClient;
use RuntimeException;
use Tests\TestCase;

/**
 * عميل EWS يبني SOAP الصحيح ويحلّل الرد دون شبكة.
 *
 * الحقن ($poster) يلتقط كل طلب XML ويعيد ردّاً مُعدّاً، فتُثبَّت البنية
 * والتسلسل (خصوصاً رقصة الإرسال-مع-مرفق ذات الخطوات الثلاث) وتحليل الوارد،
 * بلا اعتماد على خادم حيّ.
 */
class EwsClientTest extends TestCase
{
    /** @var array<int,string> */
    private array $sent = [];

    private function client(callable $responder): EwsClient
    {
        $this->sent = [];

        return new EwsClient('https://ews.test/EWS/Exchange.asmx', 'user@test', 'pw', false,
            function (string $xml) use ($responder): string {
                $this->sent[] = $xml;
                // ردود EWS الحقيقية تُصرِّح بمساحات الأسماء على الجذر؛ نحاكيها
                // كي يطابقها التحليل بـ getElementsByTagNameNS كما في الإنتاج.
                $body = $responder($xml, count($this->sent) - 1);

                return str_replace('<x>', '<x xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types"'
                    . ' xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages">', $body);
            });
    }

    private const SUCCESS = '<m:ResponseMessages><m:CreateItemResponseMessage ResponseClass="Success">'
        . '<m:ResponseCode>NoError</m:ResponseCode></m:CreateItemResponseMessage></m:ResponseMessages>';

    public function test_send_without_attachments_is_one_send_and_save_request(): void
    {
        $client = $this->client(fn () => '<x>' . self::SUCCESS . '</x>');

        $client->sendMessage('موضوع الاختبار', '<p>نص</p>', 'trainee@example.test');

        $this->assertCount(1, $this->sent, 'رسالة بلا مرفق = طلب واحد');
        $this->assertStringContainsString('MessageDisposition="SendAndSaveCopy"', $this->sent[0]);
        $this->assertStringContainsString('<t:EmailAddress>trainee@example.test</t:EmailAddress>', $this->sent[0]);
        // الموضوع العربي يمرّ كما هو (UTF-8) داخل XML صالح.
        $this->assertStringContainsString('موضوع الاختبار', $this->sent[0]);
    }

    public function test_send_with_attachment_runs_create_attach_send_in_order(): void
    {
        $responder = function (string $xml): string {
            if (str_contains($xml, 'CreateItem')) {
                return '<x><m:ResponseMessages><m:CreateItemResponseMessage ResponseClass="Success">'
                    . '<m:Items><t:Message><t:ItemId Id="ITEM1" ChangeKey="CK1"/></t:Message></m:Items>'
                    . '</m:CreateItemResponseMessage></m:ResponseMessages></x>';
            }
            if (str_contains($xml, 'CreateAttachment')) {
                return '<x><m:ResponseMessages><m:CreateAttachmentResponseMessage ResponseClass="Success">'
                    . '<m:Attachments><t:FileAttachment><t:AttachmentId Id="ATT1" RootItemId="ITEM1" RootItemChangeKey="CK2"/>'
                    . '</t:FileAttachment></m:Attachments></m:CreateAttachmentResponseMessage></m:ResponseMessages></x>';
            }

            return '<x><m:ResponseMessages><m:SendItemResponseMessage ResponseClass="Success">'
                . '<m:ResponseCode>NoError</m:ResponseCode></m:SendItemResponseMessage></m:ResponseMessages></x>';
        };
        $client = $this->client($responder);

        $client->sendMessage('س', '<p>ن</p>', 'to@example.test', [
            ['name' => 'ملف.pdf', 'content' => '%PDF-1.4 test'],
        ]);

        $this->assertCount(3, $this->sent, 'CreateItem → CreateAttachment → SendItem');
        $this->assertStringContainsString('MessageDisposition="SaveOnly"', $this->sent[0]);
        $this->assertStringContainsString('<m:CreateAttachment>', $this->sent[1]);
        $this->assertStringContainsString(base64_encode('%PDF-1.4 test'), $this->sent[1]);
        // SendItem must use the ChangeKey RETURNED by CreateAttachment (CK2), not CK1.
        $this->assertStringContainsString('<m:SendItem', $this->sent[2]);
        $this->assertStringContainsString('ChangeKey="CK2"', $this->sent[2]);
    }

    public function test_a_non_success_response_raises_with_the_servers_reason(): void
    {
        $client = $this->client(fn () => '<x><m:ResponseMessages><m:CreateItemResponseMessage ResponseClass="Error">'
            . '<m:MessageText>Mailbox cannot be accessed</m:MessageText></m:CreateItemResponseMessage></m:ResponseMessages></x>');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Mailbox cannot be accessed');

        $client->sendMessage('س', 'ن', 'to@example.test');
    }

    public function test_fetch_inbox_parses_messages_and_skips_those_without_message_id(): void
    {
        $responder = function (string $xml): string {
            if (str_contains($xml, 'FindItem')) {
                return '<x><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Success">'
                    . '<m:RootFolder><t:Items>'
                    . '<t:Message><t:ItemId Id="A"/></t:Message>'
                    . '<t:Message><t:ItemId Id="B"/></t:Message>'
                    . '</t:Items></m:RootFolder></m:FindItemResponseMessage></m:ResponseMessages></x>';
            }

            // GetItem: one message has an InternetMessageId, the other does not.
            return '<x><m:ResponseMessages><m:GetItemResponseMessage ResponseClass="Success"><m:Items>'
                . '<t:Message>'
                . '<t:Subject>ردّي</t:Subject>'
                . '<t:DateTimeReceived>2026-08-03T12:00:00Z</t:DateTimeReceived>'
                . '<t:Body BodyType="Text">نص الرد العربي</t:Body>'
                . '<t:InternetMessageId>&lt;abc@example.test&gt;</t:InternetMessageId>'
                . '<t:Sender><t:Mailbox><t:EmailAddress>trainee@example.test</t:EmailAddress></t:Mailbox></t:Sender>'
                . '</t:Message>'
                . '<t:Message><t:Subject>بلا معرّف</t:Subject><t:Body BodyType="Text">x</t:Body></t:Message>'
                . '</m:Items></m:GetItemResponseMessage></m:ResponseMessages></x>';
        };
        $client = $this->client($responder);

        $out = $client->fetchInbox('trainee@example.test', new \DateTimeImmutable('2026-08-01T00:00:00Z'));

        $this->assertCount(1, $out, 'الرسالة بلا InternetMessageId تُتخطّى لتعذّر ضمان عدم التكرار');
        $this->assertSame('<abc@example.test>', $out[0]['internet_message_id']);
        $this->assertSame('ردّي', $out[0]['subject']);
        $this->assertSame('نص الرد العربي', $out[0]['body']);
        $this->assertSame('trainee@example.test', $out[0]['from']);
    }

    public function test_fetch_inbox_restricts_by_sender_and_received_date(): void
    {
        $client = $this->client(fn (string $xml) => str_contains($xml, 'FindItem')
            ? '<x><m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Success"><m:RootFolder><t:Items/></m:RootFolder></m:FindItemResponseMessage></m:ResponseMessages></x>'
            : '<x><m:ResponseMessages><m:GetItemResponseMessage ResponseClass="Success"><m:Items/></m:GetItemResponseMessage></m:ResponseMessages></x>');

        $client->fetchInbox('who@example.test', new \DateTimeImmutable('2026-08-02T09:30:00Z'));

        $find = $this->sent[0];
        $this->assertStringContainsString('who@example.test', $find);
        $this->assertStringContainsString('2026-08-02T09:30:00Z', $find);
        $this->assertStringContainsString('DistinguishedFolderId Id="inbox"', $find);
    }
}
