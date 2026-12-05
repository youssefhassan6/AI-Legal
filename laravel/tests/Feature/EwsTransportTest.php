<?php

namespace Tests\Feature;

use App\Models\OutboxEmail;
use App\Models\Trainee;
use App\Services\AgentClient;
use App\Services\Ews\EwsClient;
use App\Services\Ews\EwsMailer;
use App\Services\InboxPoller;
use App\Services\SimulationEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * حين MAIL_TRANSPORT=ews، الإرسال والاستقصاء يمرّان عبر EWS/443 لا SMTP/IMAP.
 *
 * هذه القناة هي الوحيدة السالكة على خادم zamakhchary (المنافذ الأخرى محجوبة)،
 * فالتبديل يجب أن يوجّه رسائل الشخصيات إلى EWS، ويجب أن يُقيَّم ردٌّ وصل عبرها.
 */
class EwsTransportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mailboxes.transport' => 'ews',
            'mailboxes.accounts' => [
                'khalid@zamakhchary.com' => $this->account('khalid@zamakhchary.com', 'khalid'),
                'fahad@zamakhchary.com' => $this->account('fahad@zamakhchary.com', 'fahad'),
            ],
        ]);
    }

    private function account(string $address, string $mailer): array
    {
        return [
            'address' => $address,
            'mailer' => $mailer,
            'imap' => ['host' => '', 'port' => 993, 'username' => $address, 'password' => '', 'encryption' => 'ssl', 'validate_cert' => false],
            'ews' => ['endpoint' => 'https://ews.test/EWS/Exchange.asmx', 'username' => $address, 'password' => 'pw', 'verify' => false],
        ];
    }

    private function fakeAgent(string $missionFrom): void
    {
        $agent = Mockery::mock(AgentClient::class);
        $agent->shouldReceive('mission')->andReturn([
            'id' => 1, 'day' => 1, 'title' => 'م', 'goal' => 'ه',
            'email' => ['from' => $missionFrom, 'subject' => 'قضية', 'body' => 'نص المهمة', 'attachments' => []],
            'attachments' => [],
        ]);
        $agent->shouldReceive('evaluate')->andReturn([
            'reply' => ['from' => $missionFrom, 'subject' => 'رد', 'body' => 'رد الشخصية', 'attachments' => []],
            'competencies' => ['legal_analysis' => 10, 'communication' => 10, 'client_management' => 10, 'professionalism' => 10],
            'score' => 60, 'status' => 'average', 'feedback' => ['ملاحظة'], 'next_action' => 'التالي',
            'injection_flagged' => false,
        ]);
        $agent->shouldReceive('documents')->andReturn([]);
        $this->app->instance(AgentClient::class, $agent);
    }

    public function test_dispatch_sends_a_mission_email_over_ews(): void
    {
        $this->fakeAgent('خالد <khalid@zamakhchary.com>');

        // عميل EWS حقيقي بحاقن يلتقط SOAP بدل الاتصال بالشبكة. إغلاق عادي بـ
        // use(&$captured): سهم fn سيلتقط $captured بالقيمة فلا تصل التعديلات.
        $captured = [];
        $factory = function (array $ews) use (&$captured) {
            return new EwsClient(
                $ews['endpoint'], $ews['username'], $ews['password'], false,
                function (string $xml) use (&$captured) {
                    $captured[] = $xml;

                    return '<x xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages">'
                        . '<m:ResponseMessages><m:CreateItemResponseMessage ResponseClass="Success">'
                        . '<m:ResponseCode>NoError</m:ResponseCode></m:CreateItemResponseMessage></m:ResponseMessages></x>';
                }
            );
        };
        // نبني المحرّك صراحةً بـ EwsMailer المحقون: الحاوية قد تفضّل قيمة
        // new EwsMailer() الافتراضية في المُنشئ على الربط، فنتجاوز الالتباس.
        $engine = new SimulationEngine(app(AgentClient::class), new EwsMailer($factory));
        $trainee = $engine->registerTrainee('t@example.test', 'متدرب');
        OutboxEmail::where('trainee_id', $trainee->id)->update(['send_after' => now()->subMinute()]);

        $this->assertSame(1, $engine->dispatchDue());

        $item = OutboxEmail::where('trainee_id', $trainee->id)->where('kind', 'mission')->first();
        $this->assertSame('ews', $item->delivery, 'الرسالة سُلّمت عبر EWS');
        $this->assertNotEmpty($captured, 'صدر طلب SOAP واحد على الأقل');
        $this->assertStringContainsString('MessageDisposition="SendAndSaveCopy"', $captured[0]);
        $this->assertStringContainsString('<t:EmailAddress>t@example.test</t:EmailAddress>', $captured[0]);
    }

    public function test_a_reply_fetched_over_ews_is_graded(): void
    {
        $this->fakeAgent('فهد <fahad@zamakhchary.com>');

        $trainee = Trainee::create(['name' => 'متدرب', 'email' => 'trainee@example.test', 'current_mission' => 1]);

        // رد المتدرب كما يعيده EWS: FindItem ثم GetItem.
        $poster = function (string $xml) use ($trainee) {
            if (str_contains($xml, 'FindItem')) {
                return '<x xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types"'
                    . ' xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages">'
                    . '<m:ResponseMessages><m:FindItemResponseMessage ResponseClass="Success"><m:RootFolder><t:Items>'
                    . '<t:Message><t:ItemId Id="R1"/></t:Message>'
                    . '</t:Items></m:RootFolder></m:FindItemResponseMessage></m:ResponseMessages></x>';
            }

            return '<x xmlns:t="http://schemas.microsoft.com/exchange/services/2006/types"'
                . ' xmlns:m="http://schemas.microsoft.com/exchange/services/2006/messages">'
                . '<m:ResponseMessages><m:GetItemResponseMessage ResponseClass="Success"><m:Items><t:Message>'
                . '<t:Subject>رد المتدرب</t:Subject>'
                . '<t:DateTimeReceived>2099-01-01T00:00:00Z</t:DateTimeReceived>'
                . '<t:Body BodyType="Text">هذا ردّي على المهمة.</t:Body>'
                . '<t:InternetMessageId>&lt;reply-1@example.test&gt;</t:InternetMessageId>'
                . '<t:Sender><t:Mailbox><t:EmailAddress>' . $trainee->email . '</t:EmailAddress></t:Mailbox></t:Sender>'
                . '</t:Message></m:Items></m:GetItemResponseMessage></m:ResponseMessages></x>';
        };
        $fakeClient = new EwsClient('https://ews.test/EWS/Exchange.asmx', 'fahad@zamakhchary.com', 'pw', false, $poster);

        // نبني الاستقصاء بحيث يعيد ewsClientFor العميلَ المُحاكى.
        $poller = Mockery::mock(InboxPoller::class . '[ewsClientFor]', [app(SimulationEngine::class)])
            ->shouldAllowMockingProtectedMethods();
        $poller->shouldReceive('ewsClientFor')->andReturn($fakeClient);

        $processed = $poller->poll();

        $this->assertGreaterThanOrEqual(1, $processed);
        $this->assertSame(1, $trainee->attempts()->count(), 'الرد الوارد عبر EWS قُيّم وسُجّل');
    }
}
