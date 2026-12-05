<?php

namespace Tests\Feature;

use App\Models\OutboxEmail;
use App\Models\Trainee;
use App\Models\User;
use App\Services\SimulationEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * القضية الكاملة تُحرَّر من اللوحة ولا تعبر إلى مسار البريد أبداً.
 *
 * الـ Agent يملك القضية ويحرسها بإسقاطات التسليم؛ ما يُختبر هنا هو نصف
 * Laravel من الحد: أن التحرير خلف صلاحية المشرف، وأن ما يُبنى منه البريد
 * يُنتقى حقلاً حقلاً — فحتى Agent يعيد حقولاً زائدة (نسخة أقدم، أو أحدث لم
 * تُنشر بعد) لا يستطيع أن يدفع سرّاً إلى صندوق المتدرب عبر هذه الطبقة.
 */
class FullCaseTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    private function fakeAgent(array $extra = []): void
    {
        Http::fake($extra + [
            '*/admin/simulations/*' => Http::response(['id' => 'sim-1', 'revision' => 3]),
            '*' => Http::response(['id' => 'sim-1', 'revision' => 3]),
        ]);
    }

    public function test_the_full_case_may_only_be_written_by_an_admin(): void
    {
        $this->fakeAgent();

        $this->putJson('/api/admin/simulations/sim-1/full-case', ['summary' => 'س'])
            ->assertStatus(401);

        $this->actingAs(User::factory()->create())
            ->putJson('/api/admin/simulations/sim-1/full-case', ['summary' => 'س'])
            ->assertStatus(403);

        Http::assertNothingSent();
    }

    public function test_a_write_reaches_the_agent_with_the_admins_identity_and_revision(): void
    {
        $this->fakeAgent();

        $this->actingAs($this->admin)
            ->putJson('/api/admin/simulations/sim-1/full-case', [
                'summary' => 'ملخص القضية الكاملة',
                'facts' => [['id' => 'delay', 'text' => 'تأخر التسليم 45 يوماً.', 'hidden' => false]],
                'revision' => 2,
            ])
            ->assertStatus(200);

        Http::assertSent(function ($request) {
            $data = $request->data();

            return str_contains($request->url(), '/admin/simulations/sim-1/full-case')
                && $request->method() === 'PUT'
                && $data['summary'] === 'ملخص القضية الكاملة'
                && $data['facts'][0]['id'] === 'delay'
                && $data['updated_by'] === $this->admin->email
                && $data['revision'] === 2;
        });
    }

    public function test_only_the_sent_sections_travel_so_a_partial_save_erases_nothing(): void
    {
        $this->fakeAgent();

        $this->actingAs($this->admin)
            ->putJson('/api/admin/simulations/sim-1/full-case', ['legal_analysis' => 'تحليل'])
            ->assertStatus(200);

        Http::assertSent(function ($request) {
            $data = $request->data();

            return ! array_key_exists('summary', $data)
                && ! array_key_exists('facts', $data)
                && $data['legal_analysis'] === 'تحليل';
        });
    }

    public function test_a_malformed_fact_identifier_never_reaches_the_agent(): void
    {
        $this->fakeAgent();

        $response = $this->actingAs($this->admin)
            ->putJson('/api/admin/simulations/sim-1/full-case', [
                'facts' => [['id' => 'واقعة ١', 'text' => 'نص']],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['facts.0.id']);

        $this->assertSame(
            'معرّف الواقعة بحروف إنجليزية صغيرة وأرقام فقط.',
            $response->json('errors')['facts.0.id'][0],
        );

        Http::assertNothingSent();
    }

    public function test_a_mission_email_is_built_from_delivery_fields_only(): void
    {
        // Agent يعيد — عمداً — حقولاً لا تخص التسليم: القضية الكاملة، وهدف
        // المهمة، ودلالة المستند. لا شيء منها يجوز أن يظهر في صف البريد.
        Http::fake([
            '*/simulations/builtin/missions/1' => Http::response([
                'id' => 1,
                'day' => 1,
                'title' => 'قضية جديدة',
                'email' => [
                    'from' => 'خالد <khalid@zamakhchary.com>',
                    'subject' => 'قضية جديدة',
                    'body' => 'اطلع على المرفقات.',
                    'attachments' => ['case_summary'],
                ],
                'attachments' => [
                    [
                        'id' => 'case_summary',
                        'title' => 'ملخص القضية',
                        'content' => 'وقائع مبدئية.',
                        'significance' => 'سر: رواية العميل لا مستند محايد.',
                    ],
                ],
                'goal' => 'سر: هدف المهمة الداخلي.',
                'full_case' => ['correct_position' => 'سر: الموقف الصحيح المتوقع.'],
            ]),
            '*' => Http::response([]),
        ]);

        $trainee = Trainee::create(['email' => 'x@t.test', 'name' => 'متدرب']);
        app(SimulationEngine::class)->queueMissionEmail($trainee, 1);

        $row = OutboxEmail::where('trainee_id', $trainee->id)->firstOrFail();
        $serialized = json_encode($row->toArray(), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('سر:', $serialized);
        $this->assertSame(['case_summary'], $row->attachments);
        $this->assertStringContainsString('اطلع على المرفقات.', $row->body);
    }
}
