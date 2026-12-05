<?php

namespace Tests\Feature;

use App\Console\Commands\AdoptLegacyOverrides;
use App\Models\Setting;
use App\Models\Trainee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * النصف الذي لا يراه الـ Agent من الانتقال: جدول المتدربين.
 *
 * الشرط الحاكم أن أحداً في منتصف تدريبه لا يتغير عليه المحتوى. الـ Agent يصبّ
 * التعديلات القديمة في محاكاة مستقلة، وهذا الأمر ينقل إليها من كان يتلقاها.
 */
class LegacyOverridesTest extends TestCase
{
    use RefreshDatabase;

    private function fakeAgentSaysMigrated(?string $simulationId): void
    {
        Http::fake([
            '*/admin/simulations/legacy-overrides' => Http::response([
                'simulation_id' => $simulationId,
            ]),
        ]);
    }

    public function test_existing_trainees_move_onto_the_migrated_simulation(): void
    {
        $this->fakeAgentSaysMigrated('builtin-customized');

        $trainee = Trainee::create([
            'email' => 'old@x.test', 'name' => 'قديم', 'current_mission' => 4,
        ]);
        $trainee->attempts()->create([
            'mission_id' => 3, 'subject' => 'س', 'body' => 'ن', 'score' => 70,
            'status' => 'average', 'competencies' => [], 'feedback' => [], 'next_action' => 'ت',
        ]);

        $this->artisan('sim:adopt-legacy-overrides')->assertExitCode(0);

        $this->assertSame('builtin-customized', $trainee->fresh()->simulation_id);
        $this->assertSame('builtin-customized', $trainee->attempts()->first()->simulation_id);
        // ولا شيء آخر يتحرك: نفس المهمة، نفس التاريخ.
        $this->assertSame(4, $trainee->fresh()->current_mission);
        $this->assertSame(1, $trainee->attempts()->count());
    }

    public function test_it_is_idempotent(): void
    {
        $this->fakeAgentSaysMigrated('builtin-customized');
        Trainee::create(['email' => 'a@x.test', 'name' => 'أ']);

        $this->artisan('sim:adopt-legacy-overrides')->assertExitCode(0);

        // متدرب جديد بعد الانتقال يبدأ على القضية المدمجة ويجب ألا يُنقل.
        Trainee::create(['email' => 'b@x.test', 'name' => 'ب']);
        $this->artisan('sim:adopt-legacy-overrides')->assertExitCode(0);

        $this->assertSame('builtin', Trainee::where('email', 'b@x.test')->first()->simulation_id);
    }

    public function test_no_legacy_overrides_leaves_everyone_on_the_builtin_case(): void
    {
        $this->fakeAgentSaysMigrated(null);
        Trainee::create(['email' => 'a@x.test', 'name' => 'أ']);

        $this->artisan('sim:adopt-legacy-overrides')->assertExitCode(0);

        $this->assertSame('builtin', Trainee::first()->simulation_id);
        $this->assertDatabaseHas('settings', ['key' => AdoptLegacyOverrides::GUARD_KEY]);
    }

    /**
     * deploy.sh يعمل تحت `set -euo pipefail`، والـ Agent قد يكون في منتصف إعادة
     * التشغيل: الفشل هنا لا يوقف النشر ولا يُعلَّم منتهياً.
     */
    public function test_an_unreachable_agent_does_not_fail_the_deploy_or_mark_done(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        Trainee::create(['email' => 'a@x.test', 'name' => 'أ']);

        $this->artisan('sim:adopt-legacy-overrides')->assertExitCode(0);

        $this->assertSame('builtin', Trainee::first()->simulation_id);
        $this->assertDatabaseMissing('settings', ['key' => AdoptLegacyOverrides::GUARD_KEY]);
    }
}
