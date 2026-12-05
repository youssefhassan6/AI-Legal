<?php

namespace Tests\Feature;

use App\Models\OutboxEmail;
use App\Models\Setting;
use App\Models\Trainee;
use App\Models\User;
use App\Services\WorkingHours;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SimulationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    /**
     * الـ Agent مزيَّف على مساراته المُوجَّهة بمحاكاة.
     *
     * `$nextMissionId` هو ما يقرر النهاية الآن: null يعني "لا مهمة بعدها" أي
     * أن المحاكاة انتهت — لا ثابتَ FINAL_MISSION في Laravel يقارن به.
     */
    private function simulateBody(int $score, string $status, ?int $nextMissionId): array
    {
        $comp = $status === 'poor' ? 20 : 90;

        return [
            'reply' => ['from' => 'خالد <khalid@zamakhchary.com>', 'subject' => 'رد: قضية جديدة', 'body' => 'أحسنت.', 'attachments' => []],
            'competencies' => ['legal_analysis' => $comp, 'communication' => $comp, 'client_management' => $comp, 'professionalism' => $comp],
            'score' => $score, 'status' => $status,
            'feedback' => ['ملاحظة'], 'next_action' => 'التالي',
            'mission_id' => 1, 'day' => 1, 'weights' => [], 'next_mission_id' => $nextMissionId,
        ];
    }

    /**
     * @param  list<int|null>|null  $nextIds  ردود /simulate بالترتيب، معرّفاً بعد آخر.
     */
    private function fakeAgent(
        int $score = 90,
        string $status = 'excellent',
        ?int $nextMissionId = 2,
        string $sim = 'builtin',
        ?array $nextIds = null,
    ): void {
        $comp = $status === 'poor' ? 20 : 90;

        // تسلسل لا نداء متكرر لـ Http::fake: الـ stub الأول المطابق هو من يفوز
        // في Laravel، فإعادة التزييف داخل حلقة لا تغيّر شيئاً بصمت.
        $simulate = $nextIds === null
            ? Http::response($this->simulateBody($score, $status, $nextMissionId))
            : array_reduce(
                $nextIds,
                fn ($sequence, $id) => $sequence->push($this->simulateBody($score, $status, $id)),
                Http::sequence(),
            );

        Http::fake([
            '*/health' => Http::response(['status' => 'ok']),
            '*/simulations/*/missions/*' => Http::response([
                'id' => 1, 'day' => 1, 'title' => 'قضية جديدة',
                'goal' => 'اختبار',
                'simulation_id' => $sim,
                'email' => [
                    'from' => 'خالد <khalid@zamakhchary.com>',
                    'subject' => 'قضية جديدة — نزاع عقد توريد',
                    'body' => 'مرحباً بك في القضية.',
                    'attachments' => ['case_summary'],
                ],
                'attachments' => [['id' => 'case_summary', 'title' => 'ملخص القضية', 'content' => 'المحتوى']],
            ]),
            '*/simulations/*/missions' => Http::response([
                'days' => ['1' => [['id' => 1, 'day' => 1, 'title' => 'قضية جديدة', 'character' => 'khaled', 'subject' => 'س']]],
            ]),
            '*/simulations/*/documents' => Http::response([
                ['id' => 'case_summary', 'title' => 'ملخص القضية', 'content' => 'المحتوى'],
            ]),
            '*/simulations' => Http::response([
                'items' => [[
                    'id' => 'builtin', 'name' => 'القضية المدمجة', 'state' => 'published',
                    'builtin' => true, 'mission_count' => 8, 'publishable' => true,
                ]],
            ]),
            '*/simulate' => $simulate,
        ]);
    }

    public function test_guest_cannot_access_admin_api(): void
    {
        $this->getJson('/api/admin/trainees')->assertStatus(401);
        $this->postJson('/api/admin/trainees', [])->assertStatus(401);
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_non_admin_user_cannot_access_dashboard_or_admin_api(): void
    {
        $user = User::factory()->create(); // is_admin defaults to false

        $this->actingAs($user)->get('/dashboard')->assertStatus(403);
        $this->actingAs($user)->getJson('/api/admin/trainees')->assertStatus(403);
        $this->actingAs($user)->postJson('/api/admin/trainees', [])->assertStatus(403);
    }

    public function test_admin_cannot_access_dev_panel(): void
    {
        // The dev panel is a separate role, and as of 004-security-hardening its
        // routes are not registered at all unless DEV_PANEL_ENABLED is true. So in
        // the default configuration an admin gets 404 (the panel does not exist
        // here) rather than 403 (it exists but you may not have it).
        //
        // The 403 path — an authenticated admin refused by DevAuth while the panel
        // IS enabled — is covered by DevPanelExposureTest.
        $this->actingAs($this->admin)->get('/dev')->assertStatus(404);
        $this->actingAs($this->admin)->getJson('/dev/api/overview')->assertStatus(404);
    }

    public function test_registration_route_is_disabled(): void
    {
        $this->get('/register')->assertStatus(404);
    }

    public function test_admin_can_login_and_see_dashboard(): void
    {
        $this->post('/login', [
            'email' => $this->admin->email,
            'password' => 'password',
        ])->assertRedirect('/dashboard');

        $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    }

    public function test_register_trainee_queues_first_mission_email(): void
    {
        $this->fakeAgent();

        $this->actingAs($this->admin)
            ->postJson('/api/admin/trainees', ['name' => 'سارة الأحمد', 'email' => 'sara@example.com'])
            ->assertCreated();

        $this->assertDatabaseHas('trainees', ['email' => 'sara@example.com', 'current_mission' => 1]);

        $this->assertSame(0, OutboxEmail::where('kind', 'welcome')->count());

        $mission = OutboxEmail::where('kind', 'mission')->first();
        $this->assertNotNull($mission);
        $this->assertSame(['case_summary'], $mission->attachments);
        $this->assertStringContainsString('خالد', $mission->from_name);
        $this->assertStringContainsString('سارة الأحمد', $mission->body);
    }

    public function test_instant_mode_sends_everything_now(): void
    {
        $this->fakeAgent();
        Setting::put(['instant_mode' => 1]);

        $this->actingAs($this->admin)
            ->postJson('/api/admin/trainees', ['name' => 'سارة الأحمد', 'email' => 'sara@example.com'])
            ->assertCreated();

        foreach (OutboxEmail::all() as $email) {
            $this->assertTrue($email->send_after->lte(now()), $email->kind . ' should be due now');
        }

        // رد وارد في الوضع الفوري: رد الشخصية مستحق الآن أيضاً
        $this->actingAs($this->admin)
            ->postJson('/api/admin/inbound', ['from_email' => 'sara@example.com', 'body' => 'إجابة'])
            ->assertOk();

        $reply = OutboxEmail::where('kind', 'reply')->first();
        $this->assertTrue($reply->send_after->lte(now()));
    }

    public function test_send_now_dispatches_pending_email(): void
    {
        $trainee = Trainee::create(['email' => 'sara@example.com', 'name' => 'سارة']);
        $email = OutboxEmail::create([
            'trainee_id' => $trainee->id, 'mission_id' => 1, 'kind' => 'mission',
            'to_email' => $trainee->email, 'from_name' => 'خالد', 'subject' => 'م', 'body' => 'ن',
            'attachments' => [], 'send_after' => now()->addDay(),
        ]);

        $this->actingAs($this->admin)
            ->postJson("/api/admin/outbox/{$email->id}/send-now")
            ->assertOk();

        $this->assertNotNull($email->fresh()->sent_at);

        // إعادة الإرسال لرسالة مرسلة مرفوضة
        $this->actingAs($this->admin)
            ->postJson("/api/admin/outbox/{$email->id}/send-now")
            ->assertStatus(400);
    }

    public function test_duplicate_trainee_rejected(): void
    {
        Trainee::create(['email' => 'sara@example.com', 'name' => 'سارة']);

        $this->actingAs($this->admin)
            ->postJson('/api/admin/trainees', ['name' => 'سارة', 'email' => 'sara@example.com'])
            ->assertStatus(422);
    }

    public function test_inbound_reply_evaluates_and_advances(): void
    {
        $this->fakeAgent();

        $trainee = Trainee::create(['email' => 'sara@example.com', 'name' => 'سارة']);

        $this->actingAs($this->admin)
            ->postJson('/api/admin/inbound', ['from_email' => 'sara@example.com', 'body' => 'إجابتي المفصلة'])
            ->assertOk()
            ->assertJsonPath('status', 'excellent');

        $trainee->refresh();
        $this->assertSame(2, $trainee->current_mission);
        $this->assertDatabaseHas('attempts', ['trainee_id' => $trainee->id, 'score' => 90]);

        // رد الشخصية + بريد المهمة التالية مجدولان
        $this->assertSame(2, OutboxEmail::whereNull('sent_at')->count());
        $reply = OutboxEmail::where('kind', 'reply')->first();
        $this->assertTrue($reply->send_after->isAfter(now()));
    }

    public function test_poor_reply_does_not_advance(): void
    {
        $this->fakeAgent(20, 'poor');

        $trainee = Trainee::create(['email' => 'sara@example.com', 'name' => 'سارة']);

        $this->actingAs($this->admin)
            ->postJson('/api/admin/inbound', ['from_email' => 'sara@example.com', 'body' => 'لا أعرف'])
            ->assertOk()
            ->assertJsonPath('status', 'poor');

        $this->assertSame(1, $trainee->refresh()->current_mission);
        $this->assertSame(1, OutboxEmail::count()); // رد الشخصية فقط، لا مهمة تالية
    }

    public function test_unknown_inbound_email_returns_404(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/admin/inbound', ['from_email' => 'ghost@x.com', 'body' => 'مرحبا'])
            ->assertStatus(404);
    }

    public function test_settings_update_and_validation(): void
    {
        $this->actingAs($this->admin)
            ->putJson('/api/admin/settings', [
                'reply_delay_minutes' => 60, 'next_mission_gap_minutes' => 10,
                'work_start' => 8, 'work_end' => 18, 'weekend_days' => '4,5',
                'instant_mode' => 0,
            ])
            ->assertOk()
            ->assertJsonPath('reply_delay_minutes', 60);

        $this->actingAs($this->admin)
            ->putJson('/api/admin/settings', [
                'reply_delay_minutes' => 60, 'next_mission_gap_minutes' => 10,
                'work_start' => 18, 'work_end' => 9, 'weekend_days' => '',
                'instant_mode' => 0,
            ])
            ->assertStatus(422);
    }

    public function test_dry_run_dispatch_marks_sent(): void
    {
        $trainee = Trainee::create(['email' => 'sara@example.com', 'name' => 'سارة']);
        OutboxEmail::create([
            'trainee_id' => $trainee->id, 'mission_id' => 1, 'kind' => 'mission',
            'to_email' => $trainee->email, 'from_name' => 'خالد', 'subject' => 'م', 'body' => 'ن',
            'attachments' => [], 'send_after' => now()->subMinute(),
        ]);

        $this->actingAs($this->admin)
            ->postJson('/api/admin/dispatch')
            ->assertOk()
            ->assertJsonPath('sent', 1);

        $this->assertSame('dry-run', OutboxEmail::first()->delivery);
    }

    public function test_reply_cleaner_strips_gmail_bidi_quotes(): void
    {
        $raw = "ردي على المهمة\n\u{202A}On Sat, Jul 11, 2026 at 3:12 PM خالد wrote:\u{202C}\n> اقتباس قديم";
        $this->assertSame('ردي على المهمة', \App\Services\InboxPoller::cleanReply($raw));
    }

    public function test_dispatch_is_idempotent(): void
    {
        $trainee = Trainee::create(['email' => 'sara@example.com', 'name' => 'سارة']);
        OutboxEmail::create([
            'trainee_id' => $trainee->id, 'mission_id' => 1, 'kind' => 'mission',
            'to_email' => $trainee->email, 'from_name' => 'خالد', 'subject' => 'م', 'body' => 'ن',
            'attachments' => [], 'send_after' => now()->subMinute(),
        ]);

        $engine = app(\App\Services\SimulationEngine::class);
        $this->assertSame(1, $engine->dispatchDue());
        $this->assertSame(0, $engine->dispatchDue());
        $this->assertSame(1, OutboxEmail::whereNotNull('sent_at')->count());
    }

    public function test_working_hours_shift(): void
    {
        $cfg = ['work_start' => 9, 'work_end' => 17, 'weekend_days' => '4,5'];

        // الأربعاء داخل الدوام
        $this->assertSame('2026-07-08 11:30', WorkingHours::shift(Carbon::parse('2026-07-08 11:30'), $cfg)->format('Y-m-d H:i'));
        // قبل الدوام
        $this->assertSame('2026-07-08 09:00', WorkingHours::shift(Carbon::parse('2026-07-08 06:15'), $cfg)->format('Y-m-d H:i'));
        // الخميس مساءً يتخطى الجمعة والسبت إلى الأحد
        $this->assertSame('2026-07-12 09:00', WorkingHours::shift(Carbon::parse('2026-07-09 19:00'), $cfg)->format('Y-m-d H:i'));
        // بدون إجازات
        $this->assertSame('2026-07-10 10:00', WorkingHours::shift(Carbon::parse('2026-07-10 10:00'), ['work_start' => 9, 'work_end' => 17, 'weekend_days' => ''])->format('Y-m-d H:i'));
    }

    /**
     * يلعب المتدرب محاكاةً بطولٍ معيّن حتى نهايتها.
     *
     * الـ Agent هو من يعلن النهاية عبر next_mission_id = null؛ اللوحة لا تعرف
     * طول أي محاكاة ولا يجوز أن تعرف.
     */
    private function playThrough(string $email, int $length): void
    {
        $nextIds = [];

        for ($i = 1; $i <= $length; $i++) {
            $nextIds[] = $i < $length ? $i + 1 : null;
        }

        $this->fakeAgent(nextIds: $nextIds);

        for ($i = 1; $i <= $length; $i++) {
            $this->actingAs($this->admin)
                ->postJson('/api/admin/inbound', ['from_email' => $email, 'body' => "إجابة {$i}"])
                ->assertOk();
        }
    }

    public function test_full_playthrough_completes(): void
    {
        Trainee::create(['email' => 'sara@example.com', 'name' => 'سارة']);

        $this->playThrough('sara@example.com', 8);

        $trainee = Trainee::where('email', 'sara@example.com')->first();
        $this->assertTrue($trainee->completed);
        $this->assertSame(8, $trainee->attempts()->count());

        // بعد الإكمال يُرفض المزيد
        $this->actingAs($this->admin)
            ->postJson('/api/admin/inbound', ['from_email' => 'sara@example.com', 'body' => 'مرحبا'])
            ->assertStatus(400);
    }

    /**
     * الاختبار الذي يثبت زوال الثابت: محاكاة من ثلاث مهام تنتهي عند الثالثة.
     *
     * مع `FINAL_MISSION = 8` كان هذا المتدرب سيبقى "قيد التدريب" إلى الأبد،
     * ينتظر مهمةً رابعة لا وجود لها.
     */
    public function test_a_three_mission_simulation_completes_at_its_own_length(): void
    {
        Trainee::create([
            'email' => 'lease@example.com',
            'name' => 'منى',
            'simulation_id' => 'sim-lease',
        ]);

        $this->playThrough('lease@example.com', 3);

        $trainee = Trainee::where('email', 'lease@example.com')->first();

        $this->assertTrue($trainee->completed);
        $this->assertSame(3, $trainee->attempts()->count());
        $this->assertSame('sim-lease', $trainee->attempts()->first()->simulation_id);
    }

    /**
     * متدربان على قضيتين مختلفتين لا يتداخلان: كل رد يُقيَّم على محاكاة صاحبه.
     */
    public function test_two_trainees_on_two_simulations_do_not_interfere(): void
    {
        $this->fakeAgent();

        Trainee::create(['email' => 'a@example.com', 'name' => 'أ']);
        Trainee::create([
            'email' => 'b@example.com', 'name' => 'ب', 'simulation_id' => 'sim-lease',
        ]);

        foreach (['a@example.com', 'b@example.com'] as $email) {
            $this->actingAs($this->admin)
                ->postJson('/api/admin/inbound', ['from_email' => $email, 'body' => 'رد'])
                ->assertOk();
        }

        $this->assertSame(
            'builtin',
            Trainee::where('email', 'a@example.com')->first()->attempts()->first()->simulation_id,
        );
        $this->assertSame(
            'sim-lease',
            Trainee::where('email', 'b@example.com')->first()->attempts()->first()->simulation_id,
        );

        // كل نداء تقييم حمل معرّف محاكاة صاحبه، لا معرّفاً واحداً للاثنين.
        Http::assertSent(fn ($request) => str_contains($request->url(), '/simulate')
            && ($request->data()['simulation_id'] ?? null) === 'sim-lease');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/simulate')
            && ($request->data()['simulation_id'] ?? null) === 'builtin');
    }

    public function test_delete_trainee_cascades(): void
    {
        $this->fakeAgent();

        $this->actingAs($this->admin)
            ->postJson('/api/admin/trainees', ['name' => 'سارة الأحمد', 'email' => 'sara@example.com']);

        $id = Trainee::first()->id;

        $this->actingAs($this->admin)
            ->deleteJson("/api/admin/trainees/{$id}")
            ->assertOk();

        $this->assertSame(0, OutboxEmail::count());
        $this->assertSame(0, Trainee::count());
    }
}
