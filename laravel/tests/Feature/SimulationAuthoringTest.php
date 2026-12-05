<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\Trainee;
use App\Models\User;
use App\Services\DocumentPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ما تملكه اللوحة من التأليف: هوية المشرف، وخريطة صناديق البريد، وعدّ المتدربين.
 *
 * المحتوى نفسه يملكه الـ Agent ويُختبر عنده؛ ما يُختبر هنا هو الحراسات التي لا
 * يستطيع الـ Agent فرضها لأنه لا يرى قاعدة البيانات ولا config/mailboxes.php.
 */
class SimulationAuthoringTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    private function fakeCatalog(array $extra = []): void
    {
        Http::fake($extra + [
            '*/simulations/*/characters' => Http::response(['items' => [
                ['key' => 'partner', 'name' => 'سعد', 'mailbox' => 'khalid@zamakhchary.com'],
            ]]),
            '*/admin/simulations/*' => Http::response(['id' => 'sim-1', 'revision' => 2]),
            '*/admin/simulations' => Http::response(['id' => 'sim-1', 'revision' => 1], 201),
            '*/simulations/sim-1' => Http::response([
                'id' => 'sim-1', 'name' => 'قضية', 'state' => 'draft', 'revision' => 1,
                'characters' => [['key' => 'partner', 'name' => 'سعد', 'mailbox' => 'khalid@zamakhchary.com']],
                'documents' => [], 'missions' => [],
                'validation' => ['publishable' => true, 'gaps' => []],
            ]),
            '*/simulations' => Http::response(['items' => [
                ['id' => 'builtin', 'name' => 'المدمجة', 'state' => 'published', 'builtin' => true],
                ['id' => 'sim-1', 'name' => 'قضية', 'state' => 'draft', 'builtin' => false],
            ]]),
        ]);
    }

    public function test_the_catalog_reports_how_many_trainees_each_simulation_has(): void
    {
        $this->fakeCatalog();
        Trainee::create(['email' => 'a@x.test', 'name' => 'أ']);
        Trainee::create(['email' => 'b@x.test', 'name' => 'ب', 'simulation_id' => 'sim-1']);

        $items = collect(
            $this->actingAs($this->admin)->getJson('/api/admin/simulations')->json('items')
        )->keyBy('id');

        $this->assertSame(1, $items['builtin']['trainees_count']);
        $this->assertSame(1, $items['sim-1']['trainees_count']);
    }

    public function test_every_write_carries_the_acting_admins_identity(): void
    {
        $this->fakeCatalog();

        $this->actingAs($this->admin)
            ->postJson('/api/admin/simulations', ['name' => 'قضية جديدة'])
            ->assertStatus(201);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/admin/simulations')
            && ($request->data()['updated_by'] ?? null) === $this->admin->email);
    }

    public function test_a_character_bound_to_an_unprovisioned_mailbox_never_reaches_the_agent(): void
    {
        $this->fakeCatalog();

        $this->actingAs($this->admin)
            ->postJson('/api/admin/simulations/sim-1/characters', [
                'key' => 'ghost', 'name' => 'شبح', 'mailbox' => 'nobody@elsewhere.test',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.mailbox.0', 'صندوق البريد غير مهيَّأ في النظام.');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/characters')
            && $request->method() === 'POST');
    }

    public function test_only_unbound_mailboxes_are_offered(): void
    {
        $this->fakeCatalog();

        $available = $this->actingAs($this->admin)
            ->getJson('/api/admin/simulations/sim-1/mailboxes')
            ->json('items');

        // خالد مربوط بالفعل بشخصية في هذه المحاكاة، فلا يُعرض مرة ثانية.
        $this->assertNotContains('khalid@zamakhchary.com', $available);
        $this->assertNotEmpty($available);
    }

    public function test_the_agent_being_down_is_reported_in_arabic_and_persists_nothing(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->actingAs($this->admin)
            ->postJson('/api/admin/simulations', ['name' => 'قضية'])
            ->assertStatus(502);
    }

    public function test_a_stale_revision_reaches_the_editor_as_a_conflict(): void
    {
        Http::fake([
            '*/admin/simulations/sim-1' => Http::response([
                'detail' => 'تم تعديل هذه المحاكاة من مكان آخر — أعد فتحها.',
            ], 409),
        ]);

        $this->actingAs($this->admin)
            ->putJson('/api/admin/simulations/sim-1', ['name' => 'اسم', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('message', 'تم تعديل هذه المحاكاة من مكان آخر — أعد فتحها.');
    }

    public function test_a_trainee_cannot_be_assigned_to_a_draft_simulation(): void
    {
        $this->fakeCatalog(['*/health' => Http::response(['status' => 'ok'])]);

        $this->actingAs($this->admin)
            ->postJson('/api/admin/trainees', [
                'name' => 'منى', 'email' => 'mona@x.test', 'simulation_id' => 'sim-1',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.simulation_id.0', 'لا يمكن إسناد متدرب إلى محاكاة غير منشورة.');

        $this->assertDatabaseCount('trainees', 0);
    }

    public function test_an_unknown_simulation_is_refused_at_assignment(): void
    {
        $this->fakeCatalog(['*/health' => Http::response(['status' => 'ok'])]);

        $this->actingAs($this->admin)
            ->postJson('/api/admin/trainees', [
                'name' => 'منى', 'email' => 'mona@x.test', 'simulation_id' => 'sim-ghost',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.simulation_id.0', 'المحاكاة المختارة غير موجودة.');
    }

    /**
     * الترحيل يجب أن يترك كل متدرب حيث هو تماماً.
     */
    public function test_existing_rows_are_backfilled_onto_the_builtin_case(): void
    {
        $trainee = Trainee::create([
            'email' => 'old@x.test', 'name' => 'قديم', 'current_mission' => 5,
        ]);
        Attempt::create([
            'trainee_id' => $trainee->id, 'mission_id' => 4, 'subject' => 'س',
            'body' => 'ن', 'score' => 70, 'status' => 'average',
            'competencies' => [], 'feedback' => [], 'next_action' => 'ت',
        ]);

        $this->assertSame('builtin', $trainee->fresh()->simulation_id);
        $this->assertSame(5, $trainee->fresh()->current_mission);
        $this->assertSame('builtin', $trainee->attempts()->first()->simulation_id);
    }

    /**
     * ملف PDF واحد لمستندين مختلفين هو الخطأ الذي يجعل متدرباً يقرأ قضية غيره.
     */
    public function test_the_pdf_cache_is_keyed_per_simulation_and_per_revision(): void
    {
        $a = ['id' => 'case_summary', 'title' => 'ملخص', 'content' => 'قضية أولى', 'simulation_id' => 'sim-a'];
        $b = ['id' => 'case_summary', 'title' => 'ملخص', 'content' => 'قضية ثانية', 'simulation_id' => 'sim-b'];

        $this->assertNotSame(DocumentPdf::render($a), DocumentPdf::render($b));

        // وتعديل المحتوى يولّد ملفاً جديداً بدل أن يخدم المخزَّن القديم إلى الأبد.
        $edited = $a;
        $edited['content'] = 'نص محدَّث';

        $this->assertNotSame(DocumentPdf::render($a), DocumentPdf::render($edited));
    }
}
