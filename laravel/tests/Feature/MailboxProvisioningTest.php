<?php

namespace Tests\Feature;

use App\Mail\CharacterEmail;
use App\Models\Mailbox;
use App\Models\OutboxEmail;
use App\Models\Trainee;
use App\Models\User;
use App\Services\MailboxProbe;
use App\Services\Mailboxes;
use App\Services\SimulationEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * صندوق يضيفه المشرف من اللوحة يجب أن يعمل كصندوق البيئة تماماً.
 *
 * الخاصية المؤكَّدة هنا ليست "الـ CRUD يعمل" بل أن مصدر الصندوق لا يغيّر
 * سلوكه: يظهر في خريطة البحث، ويُستقصى، ويُرسَل منه بمرسِله هو لا بالمرسِل
 * الافتراضي. الفرق الوحيد المسموح هو من أين يُحرَّر.
 *
 * الاتصال الحقيقي لا يُختبر هنا ولا يمكن: منافذ SMTP/IMAP محجوبة في بيئة
 * التطوير والـ CI. يُستبدل الفاحص بنسخة تُعيد نتيجة معلومة، فما يُختبر هو
 * تركيب الفحص ومصير نتيجته — لا شبكة أحد.
 */
class MailboxProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    private function fakeProbe(bool $ok = true, ?string $error = null): void
    {
        $this->app->instance(MailboxProbe::class, new class($ok, $error) extends MailboxProbe {
            public function __construct(private bool $ok, private ?string $error)
            {
            }

            public function run(array $account): array
            {
                return [
                    'ok' => $this->ok,
                    'checks' => [
                        'smtp' => ['ok' => $this->ok, 'error' => $this->error],
                        'imap' => ['ok' => $this->ok, 'error' => $this->error],
                    ],
                ];
            }
        });
    }

    private function make(array $overrides = []): Mailbox
    {
        return Mailbox::create($overrides + [
            'address' => 'sara@zamakhchary.com',
            'password' => 'secret-pass',
            'imap_host' => 'imap.example.test',
            'smtp_host' => 'smtp.example.test',
        ]);
    }

    // ------------------------------------------------------------ الإضافة

    public function test_an_admin_adds_a_mailbox_with_an_address_and_a_password(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/admin/mailboxes', [
                'address' => 'Sara@Zamakhchary.com',
                'password' => 'secret-pass',
            ])
            ->assertStatus(201);

        $mailbox = Mailbox::firstOrFail();

        $this->assertSame('sara@zamakhchary.com', $mailbox->address);
        // اسم الدخول يساوي العنوان ما لم يُذكر غيره — لا حقل فارغ يسقط الاتصال.
        $this->assertSame('sara@zamakhchary.com', $mailbox->username);
        $this->assertSame('secret-pass', $mailbox->password);
    }

    public function test_the_password_is_encrypted_at_rest_and_never_returned(): void
    {
        $mailbox = $this->make();

        $stored = \DB::table('mailboxes')->where('id', $mailbox->id)->value('password');
        $this->assertNotSame('secret-pass', $stored);

        $body = $this->actingAs($this->admin)->getJson('/api/admin/mailboxes')->getContent();

        $this->assertStringNotContainsString('secret-pass', $body);
        $this->assertStringNotContainsString($stored, $body);
        $this->assertStringNotContainsString('password', json_encode($mailbox->toArray()));
    }

    public function test_a_blank_password_on_edit_keeps_the_stored_one(): void
    {
        $mailbox = $this->make();

        $this->actingAs($this->admin)
            ->putJson("/api/admin/mailboxes/{$mailbox->id}", [
                'address' => $mailbox->address,
                'password' => '',
                'imap_host' => 'imap2.example.test',
            ])
            ->assertStatus(200);

        $this->assertSame('secret-pass', $mailbox->fresh()->password);
        $this->assertSame('imap2.example.test', $mailbox->fresh()->imap_host);
    }

    public function test_a_duplicate_address_is_refused_in_arabic(): void
    {
        $this->make();

        $this->actingAs($this->admin)
            ->postJson('/api/admin/mailboxes', ['address' => 'sara@zamakhchary.com', 'password' => 'x'])
            ->assertStatus(422)
            ->assertJsonPath('errors.address.0', 'هذا الصندوق مضاف بالفعل.');
    }

    public function test_only_an_admin_may_manage_mailboxes(): void
    {
        $this->postJson('/api/admin/mailboxes', [])->assertStatus(401);

        $this->actingAs(User::factory()->create())
            ->getJson('/api/admin/mailboxes')
            ->assertStatus(403);
    }

    // ------------------------------------------------- يسلك كصندوق البيئة

    public function test_a_new_mailbox_joins_the_lookup_map_and_the_poll_list(): void
    {
        $this->assertNull(Mailboxes::find('sara@zamakhchary.com'));

        $this->make();

        $account = Mailboxes::find('SARA@zamakhchary.com');

        $this->assertNotNull($account);
        $this->assertSame('imap.example.test', $account['imap']['host']);
        $this->assertContains(
            'sara@zamakhchary.com',
            array_column(Mailboxes::pollable(), 'address'),
        );
    }

    public function test_an_inactive_mailbox_leaves_the_map(): void
    {
        $mailbox = $this->make();
        $mailbox->update(['active' => false]);

        $this->assertNull(Mailboxes::find('sara@zamakhchary.com'));
    }

    public function test_a_blank_host_inherits_the_environment_default(): void
    {
        config(['mailboxes.defaults.imap_host' => 'imap.inherited.test']);

        $mailbox = $this->make(['imap_host' => null]);

        $this->assertSame('imap.inherited.test', $mailbox->toAccount()['imap']['host']);
    }

    public function test_mail_is_sent_through_the_new_mailboxs_own_mailer(): void
    {
        Mail::fake();
        config(['services.mailer_configured' => true]);

        $mailbox = $this->make();
        $trainee = Trainee::create(['email' => 't@x.test', 'name' => 'متدرب']);

        OutboxEmail::create([
            'trainee_id' => $trainee->id,
            'mission_id' => 1,
            'kind' => 'mission',
            'to_email' => $trainee->email,
            'from_name' => 'سارة',
            'from_email' => 'sara@zamakhchary.com',
            'subject' => 'موضوع',
            'body' => 'نص',
            'attachments' => [],
            'send_after' => now()->subMinute(),
        ]);

        Http::fake(['*' => Http::response([])]);
        app(SimulationEngine::class)->dispatchDue();

        Mail::assertSent(CharacterEmail::class, fn ($mail) => $mail->mailer === "mbx-{$mailbox->id}");
        $this->assertSame(
            'smtp.example.test',
            config("mail.mailers.mbx-{$mailbox->id}.host"),
        );
    }

    public function test_the_new_mailbox_is_offered_when_binding_a_character(): void
    {
        $this->make();

        Http::fake([
            '*/simulations/sim-1/characters' => Http::response(['items' => []]),
            '*' => Http::response([]),
        ]);

        $available = $this->actingAs($this->admin)
            ->getJson('/api/admin/simulations/sim-1/mailboxes')
            ->json('items');

        $this->assertContains('sara@zamakhchary.com', $available);
    }

    // -------------------------------------------------------------- الفحص

    public function test_a_successful_check_is_recorded_on_the_row(): void
    {
        $this->fakeProbe(true);
        $mailbox = $this->make();

        $this->actingAs($this->admin)
            ->postJson("/api/admin/mailboxes/{$mailbox->id}/test")
            ->assertStatus(200)
            ->assertJsonPath('ok', true);

        $mailbox->refresh();

        $this->assertTrue($mailbox->last_check_ok);
        $this->assertNotNull($mailbox->last_checked_at);
        $this->assertNull($mailbox->last_check_error);
    }

    public function test_a_failed_check_keeps_the_providers_own_message(): void
    {
        $this->fakeProbe(false, '535 Authentication failed');
        $mailbox = $this->make();

        $this->actingAs($this->admin)
            ->postJson("/api/admin/mailboxes/{$mailbox->id}/test")
            ->assertStatus(200)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('checks.smtp.error', '535 Authentication failed');

        $this->assertFalse($mailbox->fresh()->last_check_ok);
        $this->assertStringContainsString('SMTP: 535', $mailbox->fresh()->last_check_error);
    }

    public function test_an_environment_mailbox_can_be_checked_by_address(): void
    {
        $this->fakeProbe(true);

        $this->actingAs($this->admin)
            ->postJson('/api/admin/mailboxes/test', ['address' => 'khalid@zamakhchary.com'])
            ->assertStatus(200)
            ->assertJsonPath('ok', true);
    }

    public function test_checking_an_unknown_address_is_a_404_not_a_probe(): void
    {
        $this->fakeProbe(true);

        $this->actingAs($this->admin)
            ->postJson('/api/admin/mailboxes/test', ['address' => 'nobody@elsewhere.test'])
            ->assertStatus(404);
    }

    /**
     * الفاحص الحقيقي لا المزيَّف: بقية اختبارات الفحص تستبدله، فلا يمر كوده
     * أبداً — وأول عطل فيه كان استدعاء setTimeout على AbstractStream، وهي
     * موجودة على SocketStream وحدها. خطأ قاتل وقت التشغيل لا يراه أي اختبار
     * يستعمل بديلاً. المنفذ 1 على الاستضافة المحلية يُرفض فوراً، فلا شبكة
     * ولا انتظار.
     */
    public function test_the_real_probe_reports_a_refused_connection_instead_of_throwing(): void
    {
        $mailbox = $this->make(['smtp_host' => '127.0.0.1', 'smtp_port' => 1, 'imap_host' => '127.0.0.1', 'imap_port' => 1]);

        $result = (new MailboxProbe())->run($mailbox->toAccount());

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['checks']['smtp']['ok']);
        $this->assertNotEmpty($result['checks']['smtp']['error']);
        $this->assertFalse($result['checks']['imap']['ok']);
    }

    public function test_a_mailbox_with_no_host_fails_the_check_with_an_arabic_reason(): void
    {
        config(['mailboxes.defaults.smtp_host' => null, 'mailboxes.defaults.imap_host' => null]);

        $result = (new MailboxProbe())->run(
            $this->make(['smtp_host' => null, 'imap_host' => null])->toAccount()
        );

        $this->assertSame('لا يوجد مضيف SMTP لهذا الصندوق.', $result['checks']['smtp']['error']);
        $this->assertSame('لا يوجد مضيف IMAP لهذا الصندوق.', $result['checks']['imap']['error']);
    }

    public function test_the_probe_only_checks_the_active_transport(): void
    {
        config(['mailboxes.transport' => 'ews']);

        $checks = array_keys((new MailboxProbe())->run($this->make(['ews_endpoint' => null])->toAccount())['checks']);

        // فحص IMAP على خادم EWS يُفشل صندوقاً سليماً على بروتوكول لا يُستعمل.
        $this->assertSame(['ews'], $checks);
    }

    // -------------------------------------------------------------- الحذف

    public function test_a_mailbox_bound_to_a_character_cannot_be_deleted(): void
    {
        $mailbox = $this->make();

        Http::fake([
            '*/simulations/builtin/characters' => Http::response(['items' => [
                ['key' => 'sara', 'name' => 'سارة', 'mailbox' => 'sara@zamakhchary.com'],
            ]]),
            '*/simulations' => Http::response(['items' => [
                ['id' => 'builtin', 'name' => 'المدمجة'],
            ]]),
        ]);

        $this->actingAs($this->admin)
            ->deleteJson("/api/admin/mailboxes/{$mailbox->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['characters' => ['سارة (المدمجة)']]);

        $this->assertDatabaseCount('mailboxes', 1);
    }

    public function test_an_unbound_mailbox_is_deleted(): void
    {
        $mailbox = $this->make();

        Http::fake([
            '*/simulations/builtin/characters' => Http::response(['items' => []]),
            '*/simulations' => Http::response(['items' => [['id' => 'builtin', 'name' => 'المدمجة']]]),
        ]);

        $this->actingAs($this->admin)
            ->deleteJson("/api/admin/mailboxes/{$mailbox->id}")
            ->assertStatus(200);

        $this->assertDatabaseCount('mailboxes', 0);
    }

    public function test_deletion_is_refused_when_the_agent_cannot_be_reached(): void
    {
        $mailbox = $this->make();
        Http::fake(['*' => Http::response('', 500)]);

        $this->actingAs($this->admin)
            ->deleteJson("/api/admin/mailboxes/{$mailbox->id}")
            ->assertStatus(422);

        $this->assertDatabaseCount('mailboxes', 1);
    }
}
