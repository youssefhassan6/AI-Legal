<?php

namespace Tests\Feature;

use App\Mail\CharacterEmail;
use App\Models\OutboxEmail;
use App\Models\Trainee;
use App\Services\AgentClient;
use App\Services\Mailboxes;
use App\Services\SimulationEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

/**
 * كل شخصية ترسل من صندوقها الخاص وتُصادق بحسابه.
 *
 * قبل ذلك كان `CharacterEmail` يبني الترويسة من mail.from.address دائماً،
 * ويقصّ `SimulationEngine::fromName()` العنوان من "خالد <khalid@…>" ويرميه:
 * ثلاث شخصيات من عنوان واحد. هذه الاختبارات تثبّت أن العنوان يصل إلى
 * الترويسة، وأن المرسِل يُختار به، وأن مخرجات النموذج لا تختار الصندوق.
 */
class CharacterMailboxTest extends TestCase
{
    use RefreshDatabase;

    private function trainee(): Trainee
    {
        return Trainee::create([
            'name' => 'متدرب',
            'email' => 'trainee@example.test',
            'current_mission' => 1,
        ]);
    }

    /** يحاكي الـ Agent بمهمة يملكها العنوان المطلوب. */
    private function fakeAgent(string $missionFrom, array $replyOverrides = []): void
    {
        $agent = Mockery::mock(AgentClient::class);

        $agent->shouldReceive('mission')->andReturn([
            'id' => 1, 'day' => 1, 'title' => 'م', 'goal' => 'ه',
            'email' => ['from' => $missionFrom, 'subject' => 's', 'body' => 'b', 'attachments' => []],
            'attachments' => [],
        ]);

        $agent->shouldReceive('evaluate')->andReturn([
            'reply' => array_merge(
                ['from' => 'خالد <khalid@zamakhchary.com>', 'subject' => 'رد', 'body' => 'نص', 'attachments' => []],
                $replyOverrides
            ),
            'competencies' => [
                'legal_analysis' => 10, 'communication' => 10,
                'client_management' => 10, 'professionalism' => 10,
            ],
            'score' => 10,
            'status' => 'poor',
            'feedback' => ['ملاحظة'],
            'next_action' => 'أعد المحاولة',
            'injection_flagged' => false,
        ]);

        $agent->shouldReceive('documents')->andReturn([]);
        $this->app->instance(AgentClient::class, $agent);
    }

    public function test_the_mission_sender_address_reaches_the_outbox_row(): void
    {
        $this->fakeAgent('عبدالله <Abdullah@zamakhchary.com>');

        $item = app(SimulationEngine::class)->queueMissionEmail($this->trainee(), 3);

        $this->assertSame('عبدالله', $item->from_name);
        // حالة الأحرف تُطبَّع: الـ Agent يكتب Abdullah@ ومفاتيح الصناديق صغيرة.
        $this->assertSame('abdullah@zamakhchary.com', $item->from_email);
    }

    public function test_the_envelope_uses_the_character_address_not_the_global_one(): void
    {
        config(['mail.from.address' => 'shared@example.test']);
        $this->fakeAgent('فهد <Fahad@zamakhchary.com>');

        $item = app(SimulationEngine::class)->queueMissionEmail($this->trainee(), 4);
        $envelope = (new CharacterEmail($item, []))->envelope();

        $this->assertSame('fahad@zamakhchary.com', $envelope->from->address);
        $this->assertSame('فهد', $envelope->from->name);
    }

    public function test_each_character_address_selects_its_own_mailer(): void
    {
        $this->assertSame('khalid', Mailboxes::mailerFor('khalid@zamakhchary.com'));
        $this->assertSame('abdullah', Mailboxes::mailerFor('abdullah@zamakhchary.com'));
        $this->assertSame('fahad', Mailboxes::mailerFor('fahad@zamakhchary.com'));
    }

    /**
     * النقطة في اسم النطاق كانت تُفسَّر كفاصل مسار في config()، فيعود البحث
     * فارغاً ويُرسل كل شيء من المرسِل الافتراضي دون أي خطأ ظاهر.
     */
    public function test_an_address_containing_dots_still_resolves(): void
    {
        $this->assertNotNull(Mailboxes::find('khalid@zamakhchary.com'));
    }

    public function test_an_unknown_address_falls_back_to_the_default_mailer(): void
    {
        $this->assertNull(Mailboxes::mailerFor('nobody@elsewhere.test'));
        $this->assertNull(Mailboxes::mailerFor(''));
        $this->assertNull(Mailboxes::mailerFor(null));
    }

    public function test_a_row_without_an_address_still_sends_from_the_default(): void
    {
        config(['mail.from.address' => 'shared@example.test']);

        $item = new OutboxEmail([
            'from_name' => 'خالد', 'from_email' => null, 'subject' => 'س',
        ]);

        $this->assertSame('shared@example.test', (new CharacterEmail($item, []))->envelope()->from->address);
    }

    /**
     * `reply.from` نصٌّ يولّده النموذج. لو حدّد هو الصندوق لأمكن لمحتوى رد
     * المتدرب أن يوجّه الإرسال إلى حساب شخصية أخرى.
     */
    public function test_the_reply_mailbox_comes_from_mission_data_not_model_output(): void
    {
        $this->fakeAgent(
            missionFrom: 'فهد <fahad@zamakhchary.com>',
            replyOverrides: ['from' => 'خالد <khalid@zamakhchary.com>'],
        );

        $trainee = $this->trainee();
        app(SimulationEngine::class)->processIncoming($trainee->email, 'رد', 'نص الرد.');

        $reply = OutboxEmail::where('kind', 'reply')->firstOrFail();

        $this->assertSame('fahad@zamakhchary.com', $reply->from_email);
    }

    public function test_dispatch_sends_each_row_through_its_own_mailer(): void
    {
        Mail::fake();
        config(['services.mailer_configured' => true]);
        $this->fakeAgent('عبدالله <abdullah@zamakhchary.com>');

        $trainee = $this->trainee();
        app(SimulationEngine::class)->queueMissionEmail($trainee, 3);

        // الصف يُستحق الآن صراحةً كما في بقية اختبارات الإرسال: بالإعدادات
        // الافتراضية (9-17، بلا وضع فوري) يدفع WorkingHours::shift الموعد إلى
        // أول ساعة عمل قادمة، فلا يجد dispatchDue شيئاً مستحقاً وينهار الاختبار
        // خارج نافذة 09:00–17:00 بتوقيت UTC وحدها. الخاصية المفحوصة هي اختيار
        // المرسِل بالعنوان، لا الجدولة — ولها اختبارها المستقل.
        OutboxEmail::where('trainee_id', $trainee->id)->update(['send_after' => now()->subMinute()]);

        $this->assertSame(1, app(SimulationEngine::class)->dispatchDue());

        Mail::assertSent(CharacterEmail::class, fn ($mail) => $mail->mailer === 'abdullah');
    }

    /**
     * مفتاح اختياري مكتوب فارغاً يجب أن يرث القيمة المشتركة لا أن يصير "".
     *
     * `env('K', $default)` لا يعيد البديل إلا إن غاب المفتاح تماماً، بينما
     * .env.example يشحن كل المفاتيح الاختيارية بصيغة `K=` أي "". النتيجة كانت
     * صناديق بمضيف واسم مستخدم فارغين: `pollable()` يستبعدها كلها فيتوقف
     * الاستقصاء تماماً دون أن يُطبع خطأ واحد.
     *
     * يُحمَّل ملف الإعداد مباشرةً لأن العطل كان في قراءته للبيئة، لا في
     * Mailboxes نفسه — واختبارٌ يقرأ config() الجاهزة كان سيمرّ فوق العطل.
     */
    public function test_a_blank_optional_key_inherits_the_shared_value(): void
    {
        $this->withEnv([
            'IMAP_HOST' => 'imap.example.test',
            'IMAP_PORT' => '993',
            // كما يشحنها .env.example بالضبط
            'MAILBOX_KHALID_IMAP_HOST' => '',
            'MAILBOX_KHALID_IMAP_PORT' => '',
            'MAILBOX_KHALID_USER' => '',
            'MAILBOX_KHALID_ADDRESS' => '',
        ], function () {
            $accounts = (require config_path('mailboxes.php'))['accounts'];
            $khalid = $accounts['khalid@zamakhchary.com'];

            $this->assertSame('imap.example.test', $khalid['imap']['host']);
            $this->assertSame(993, $khalid['imap']['port']);
            $this->assertSame('khalid@zamakhchary.com', $khalid['imap']['username']);
        });
    }

    public function test_a_blank_smtp_override_inherits_the_shared_host(): void
    {
        $this->withEnv([
            'MAIL_HOST' => 'smtp.example.test',
            'MAIL_PORT' => '587',
            'MAILBOX_FAHAD_SMTP_HOST' => '',
            'MAILBOX_FAHAD_SMTP_PORT' => '',
        ], function () {
            $mailers = (require config_path('mail.php'))['mailers'];

            $this->assertSame('smtp.example.test', $mailers['fahad']['host']);
            $this->assertSame('587', $mailers['fahad']['port']);
        });
    }

    /** يشغّل $body وقيم البيئة المعطاة مطبَّقة، ثم يعيد ما كان. */
    private function withEnv(array $vars, callable $body): void
    {
        $previous = [];

        foreach ($vars as $key => $value) {
            $previous[$key] = $_ENV[$key] ?? null;
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        try {
            $body();
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === null) {
                    unset($_ENV[$key], $_SERVER[$key]);
                } else {
                    $_ENV[$key] = $_SERVER[$key] = $value;
                }
            }
        }
    }

    /** المتدرب الذي يرد على سلسلة قديمة يجب أن يُقيَّم لا أن يُهمَل رده. */
    public function test_a_reply_arriving_at_another_mailbox_is_still_graded(): void
    {
        $this->fakeAgent('فهد <fahad@zamakhchary.com>');
        $trainee = $this->trainee();

        $result = app(SimulationEngine::class)->processIncoming(
            $trainee->email, 'رد', 'نص الرد.', 'khalid@zamakhchary.com'
        );

        $this->assertNotNull($result);
        $this->assertSame(1, $trainee->attempts()->count());
    }
}
