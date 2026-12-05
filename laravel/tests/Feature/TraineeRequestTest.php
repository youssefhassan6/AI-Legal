<?php

namespace Tests\Feature;

use App\Models\Trainee;
use App\Models\TraineeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * طلبات الانضمام العامّة واعتمادها.
 *
 * المسار العام يواجه الإنترنت بلا مصادقة، فأغلب هذه الاختبارات تثبّت خصائص
 * أمنية: عدم التعداد، منع التكرار، فخّ الآليّين، والتحديد بالمعدّل — لا مجرد
 * المسار السعيد. الاعتماد يجب أن يمرّ بنفس مسار التسجيل اليدوي (متدرب + مهمة).
 */
class TraineeRequestTest extends TestCase
{
    use RefreshDatabase;

    private function fakeAgent(): void
    {
        Http::fake([
            '*/health' => Http::response(['status' => 'ok']),
            '*/simulations/*/missions/*' => Http::response([
                'id' => 1, 'day' => 1, 'title' => 'قضية', 'goal' => 'ه',
                'email' => ['from' => 'خالد <khalid@zamakhchary.com>', 'subject' => 'قضية', 'body' => 'مرحباً', 'attachments' => []],
                'attachments' => [],
            ]),
            '*/simulations/*/documents' => Http::response([]),
            // الاعتماد يتحقق أولاً من أن المحاكاة المسنَدة موجودة ومنشورة.
            '*/simulations' => Http::response(['items' => [[
                'id' => 'builtin', 'name' => 'القضية المدمجة', 'state' => 'published',
                'builtin' => true, 'mission_count' => 8,
            ]]]),
        ]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    // ---- المسار العام ----

    public function test_a_visitor_can_submit_a_join_request(): void
    {
        $res = $this->postJson('/api/request-access', ['email' => 'new@example.test']);

        $res->assertOk()->assertJson(['ok' => true]);
        $this->assertDatabaseHas('trainee_requests', [
            'email' => 'new@example.test', 'status' => 'pending',
        ]);
    }

    public function test_the_email_is_normalised_lowercase(): void
    {
        $this->postJson('/api/request-access', ['email' => '  MixedCase@Example.Test '])->assertOk();

        $this->assertDatabaseHas('trainee_requests', ['email' => 'mixedcase@example.test']);
    }

    public function test_an_invalid_email_is_rejected(): void
    {
        $this->postJson('/api/request-access', ['email' => 'not-an-email'])->assertStatus(422);
        $this->assertDatabaseCount('trainee_requests', 0);
    }

    public function test_the_honeypot_silently_blocks_bots(): void
    {
        // حقل website مملوء = آليّ: نجاح ظاهري بلا إنشاء صف.
        $res = $this->postJson('/api/request-access', [
            'email' => 'bot@example.test', 'website' => 'http://spam.example',
        ]);

        $res->assertOk()->assertJson(['ok' => true]);
        $this->assertDatabaseCount('trainee_requests', 0);
    }

    public function test_no_enumeration_for_an_existing_trainee(): void
    {
        Trainee::create(['email' => 'known@example.test', 'name' => 'قائم', 'current_mission' => 1]);

        // نفس رسالة النجاح، لكن لا صفّ جديد يكشف أن البريد مسجَّل.
        $this->postJson('/api/request-access', ['email' => 'known@example.test'])
            ->assertOk()->assertJson(['ok' => true]);

        $this->assertDatabaseMissing('trainee_requests', ['email' => 'known@example.test']);
    }

    public function test_a_duplicate_pending_request_is_not_stored_twice(): void
    {
        $this->postJson('/api/request-access', ['email' => 'dup@example.test'])->assertOk();
        $this->postJson('/api/request-access', ['email' => 'dup@example.test'])->assertOk();

        $this->assertSame(1, TraineeRequest::where('email', 'dup@example.test')->count());
    }

    public function test_the_public_response_never_leaks_internal_fields(): void
    {
        $res = $this->postJson('/api/request-access', ['email' => 'leak@example.test']);

        // الرد يقتصر على ok + message؛ لا id ولا ip ولا status.
        $res->assertOk()->assertJsonStructure(['ok', 'message']);
        $this->assertArrayNotHasKey('ip_address', $res->json());
        $this->assertArrayNotHasKey('id', $res->json());
    }

    public function test_the_submit_route_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/request-access', ['email' => "u{$i}@example.test"])->assertOk();
        }
        // السادس خلال الدقيقة نفسها يُرفض بـ 429.
        $this->postJson('/api/request-access', ['email' => 'u6@example.test'])->assertStatus(429);
    }

    // ---- لوحة المشرف ----

    public function test_requests_endpoint_requires_authentication(): void
    {
        TraineeRequest::create(['email' => 'x@example.test', 'status' => 'pending']);

        // زائر: لا يصل لقائمة الطلبات.
        $this->getJson('/api/admin/requests')->assertUnauthorized();
    }

    public function test_admin_can_list_requests_with_ip(): void
    {
        TraineeRequest::create(['email' => 'r@example.test', 'status' => 'pending', 'ip_address' => '203.0.113.7']);

        $res = $this->actingAs($this->admin())->getJson('/api/admin/requests');

        $res->assertOk()->assertJsonFragment(['email' => 'r@example.test', 'ip_address' => '203.0.113.7']);
    }

    public function test_approving_a_request_registers_a_trainee_and_marks_it(): void
    {
        $this->fakeAgent();
        $req = TraineeRequest::create(['email' => 'approve@example.test', 'status' => 'pending']);

        $this->actingAs($this->admin())
            ->postJson("/api/admin/requests/{$req->id}/approve")
            ->assertOk()->assertJson(['status' => 'approved']);

        $this->assertDatabaseHas('trainees', ['email' => 'approve@example.test']);
        // مهمة أولى مُجدولة عبر مسار التسجيل نفسه.
        $trainee = Trainee::where('email', 'approve@example.test')->first();
        $this->assertSame(1, $trainee->outboxEmails()->where('kind', 'mission')->count());
        $this->assertSame('approved', $req->fresh()->status);
    }

    public function test_rejecting_a_request_creates_no_trainee(): void
    {
        $req = TraineeRequest::create(['email' => 'reject@example.test', 'status' => 'pending']);

        $this->actingAs($this->admin())
            ->postJson("/api/admin/requests/{$req->id}/reject")
            ->assertOk()->assertJson(['status' => 'rejected']);

        $this->assertSame('rejected', $req->fresh()->status);
        $this->assertDatabaseMissing('trainees', ['email' => 'reject@example.test']);
    }

    public function test_approving_when_the_trainee_already_exists_is_idempotent(): void
    {
        $this->fakeAgent();
        Trainee::create(['email' => 'dup2@example.test', 'name' => 'قائم', 'current_mission' => 3]);
        $req = TraineeRequest::create(['email' => 'dup2@example.test', 'status' => 'pending']);

        $this->actingAs($this->admin())
            ->postJson("/api/admin/requests/{$req->id}/approve")
            ->assertOk();

        // لا متدرب مكرّر، ولا إعادة تعيين لتقدّمه؛ الطلب فقط يُوسم معتمَداً.
        $this->assertSame(1, Trainee::where('email', 'dup2@example.test')->count());
        $this->assertSame(3, Trainee::where('email', 'dup2@example.test')->first()->current_mission);
        $this->assertSame('approved', $req->fresh()->status);
    }

    // ---- الحذف ----

    public function test_deleting_a_request_requires_an_admin(): void
    {
        $req = TraineeRequest::create(['email' => 'x@example.test', 'status' => 'pending']);

        $this->deleteJson("/api/admin/requests/{$req->id}")->assertUnauthorized();
        $this->deleteJson('/api/admin/requests')->assertUnauthorized();

        $user = User::factory()->create();
        $this->actingAs($user)->deleteJson("/api/admin/requests/{$req->id}")->assertForbidden();
        $this->actingAs($user)->deleteJson('/api/admin/requests')->assertForbidden();

        $this->assertDatabaseHas('trainee_requests', ['id' => $req->id]);
    }

    public function test_admin_can_delete_a_request(): void
    {
        $req = TraineeRequest::create(['email' => 'junk@example.test', 'status' => 'rejected']);

        $this->actingAs($this->admin())
            ->deleteJson("/api/admin/requests/{$req->id}")
            ->assertOk()
            ->assertJson(['deleted' => $req->id]);

        $this->assertDatabaseMissing('trainee_requests', ['id' => $req->id]);
    }

    /**
     * الفرق العملي بين الحذف والرفض: منع التكرار مبنيّ على وجود طلب *معلّق*،
     * فحذف المعلّق يعيد صاحبه إلى نقطة البداية ويستطيع التقدّم من جديد.
     */
    public function test_deleting_a_pending_request_lets_the_sender_apply_again(): void
    {
        $req = TraineeRequest::create(['email' => 'again@example.test', 'status' => 'pending']);

        $this->actingAs($this->admin())->deleteJson("/api/admin/requests/{$req->id}")->assertOk();

        $this->postJson('/api/request-access', ['email' => 'again@example.test'])->assertOk();

        $this->assertSame(1, TraineeRequest::pending()->where('email', 'again@example.test')->count());
    }

    /** حذف طلب معتمَد لا يمسّ المتدرب الذي أنشأه — الصفّان مستقلان. */
    public function test_deleting_an_approved_request_keeps_the_trainee(): void
    {
        $this->fakeAgent();
        $req = TraineeRequest::create(['email' => 'kept@example.test', 'status' => 'pending']);
        $this->actingAs($this->admin())->postJson("/api/admin/requests/{$req->id}/approve")->assertOk();

        $this->actingAs($this->admin())->deleteJson("/api/admin/requests/{$req->id}")->assertOk();

        $this->assertDatabaseMissing('trainee_requests', ['id' => $req->id]);
        $this->assertDatabaseHas('trainees', ['email' => 'kept@example.test']);
    }

    /**
     * الخاصية التي يقوم عليها الزر الجماعي: الشرط في الاستعلام لا في الواجهة،
     * فطلبٌ ينتظر المراجعة لا يختفي في "تنظيف".
     */
    public function test_clearing_reviewed_requests_never_touches_pending(): void
    {
        $pending = TraineeRequest::create(['email' => 'p@example.test', 'status' => 'pending']);
        $approved = TraineeRequest::create(['email' => 'a@example.test', 'status' => 'approved']);
        $rejected = TraineeRequest::create(['email' => 'r@example.test', 'status' => 'rejected']);

        $this->actingAs($this->admin())
            ->deleteJson('/api/admin/requests')
            ->assertOk()
            ->assertJson(['deleted' => 2]);

        $this->assertDatabaseHas('trainee_requests', ['id' => $pending->id]);
        $this->assertDatabaseMissing('trainee_requests', ['id' => $approved->id]);
        $this->assertDatabaseMissing('trainee_requests', ['id' => $rejected->id]);
    }
}
