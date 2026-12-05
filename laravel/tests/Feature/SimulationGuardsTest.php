<?php

namespace Tests\Feature;

use App\Models\Trainee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * لا فعل إداري يترك متدرباً في منتصف الطريق معطوباً.
 *
 * الحراسات هنا كلها من نوع واحد: الـ Agent يملك المحتوى ولا يرى المتدربين، فلا
 * يستطيع أن يعرف أن حذف محاكاة يقطع على أحد طريقه. تُفحص قبل النداء لا بعده،
 * فلا يصل الـ Agent طلبٌ سيُرفض على أي حال.
 */
class SimulationGuardsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();

        Http::fake([
            '*/admin/simulations/*' => Http::response(['id' => 'sim-1', 'revision' => 2]),
            '*' => Http::response(['items' => []]),
        ]);
    }

    public function test_a_simulation_with_trainees_cannot_be_deleted(): void
    {
        Trainee::create(['email' => 'a@x.test', 'name' => 'أ', 'simulation_id' => 'sim-1']);
        Trainee::create(['email' => 'b@x.test', 'name' => 'ب', 'simulation_id' => 'sim-1']);

        $this->actingAs($this->admin)
            ->deleteJson('/api/admin/simulations/sim-1')
            ->assertStatus(422)
            ->assertJsonPath('trainees_count', 2);

        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    /**
     * من أكمل المحاكاة يمنع حذفها أيضاً: محاولاته تشير إلى محتواها.
     */
    public function test_a_completed_trainee_still_blocks_deletion(): void
    {
        Trainee::create([
            'email' => 'done@x.test', 'name' => 'منتهٍ',
            'simulation_id' => 'sim-1', 'completed' => true,
        ]);

        $this->actingAs($this->admin)
            ->deleteJson('/api/admin/simulations/sim-1')
            ->assertStatus(422)
            ->assertJsonPath('trainees_count', 1);
    }

    public function test_an_unused_simulation_can_be_deleted(): void
    {
        $this->actingAs($this->admin)
            ->deleteJson('/api/admin/simulations/sim-1')
            ->assertOk();
    }

    /**
     * المعرّف هو الموضع؛ إعادة الترقيم تحت متدربٍ يجري تجعل `current_mission`
     * يشير فجأة إلى مهمة أخرى.
     */
    public function test_missions_cannot_be_reordered_while_someone_is_mid_run(): void
    {
        Trainee::create(['email' => 'run@x.test', 'name' => 'جارٍ', 'simulation_id' => 'sim-1']);

        $this->actingAs($this->admin)
            ->putJson('/api/admin/simulations/sim-1/missions/order', ['order' => [2, 1]])
            ->assertStatus(422)
            ->assertJsonPath('trainees_count', 1);
    }

    public function test_a_mission_cannot_be_deleted_while_someone_is_mid_run(): void
    {
        Trainee::create(['email' => 'run@x.test', 'name' => 'جارٍ', 'simulation_id' => 'sim-1']);

        $this->actingAs($this->admin)
            ->deleteJson('/api/admin/simulations/sim-1/missions/2')
            ->assertStatus(422);
    }

    /**
     * من أكمل لا يمنع إعادة الترتيب: لم يعد أمامه مهمة قادمة تتحرك تحته.
     */
    public function test_completed_trainees_do_not_block_reordering(): void
    {
        Trainee::create([
            'email' => 'done@x.test', 'name' => 'منتهٍ',
            'simulation_id' => 'sim-1', 'completed' => true,
        ]);

        $this->actingAs($this->admin)
            ->putJson('/api/admin/simulations/sim-1/missions/order', ['order' => [2, 1]])
            ->assertOk();
    }

    public function test_guests_cannot_touch_authoring(): void
    {
        $this->getJson('/api/admin/simulations')->assertStatus(401);
        $this->postJson('/api/admin/simulations', ['name' => 'س'])->assertStatus(401);
        $this->deleteJson('/api/admin/simulations/sim-1')->assertStatus(401);
    }
}
