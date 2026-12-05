<?php

namespace Tests\Feature;

use App\Models\OutboxEmail;
use App\Models\Trainee;
use App\Models\User;
use App\Services\SimulationEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * المشرف يملك على البريد أكثر من النظر إليه: يحذف الصف، وحذفُ المعلّق إلغاءٌ
 * للإرسال.
 *
 * قبل ذلك كانت اللوحة تعرض الطابور بزر "أرسل الآن" وحده. رسالة مجدولة لا
 * يريدها أحد — لقضية أُلغيت، أو عالقة تعيد المحاولة كل 15 ثانية — لم يكن
 * إيقافها ممكناً إلا بتحرير قاعدة البيانات على الخادم.
 *
 * الخاصية الحرجة هنا هي أن "حذف المرسَل" الجماعي لا يمسّ المعلّق: زرٌّ تنظيفٍ
 * يبتلع بريداً لم يُرسل بعد يوقف محاكاةً جارية بلا أثر يدل عليه.
 */
class OutboxDeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    private function row(array $overrides = []): OutboxEmail
    {
        $trainee = Trainee::firstOrCreate(
            ['email' => 'trainee@example.test'],
            ['name' => 'متدرب'],
        );

        return OutboxEmail::create(array_merge([
            'trainee_id' => $trainee->id,
            'mission_id' => 1,
            'kind' => 'mission',
            'to_email' => $trainee->email,
            'from_name' => 'خالد',
            'from_email' => 'khalid@zamakhchary.com',
            'subject' => 'موضوع',
            'body' => 'نص',
            'attachments' => [],
            'send_after' => now()->subMinute(),
        ], $overrides));
    }

    public function test_guest_and_non_admin_are_blocked(): void
    {
        $row = $this->row();

        $this->deleteJson("/api/admin/outbox/{$row->id}")->assertStatus(401);
        $this->deleteJson('/api/admin/outbox')->assertStatus(401);

        $user = User::factory()->create();
        $this->actingAs($user)->deleteJson("/api/admin/outbox/{$row->id}")->assertStatus(403);
        $this->actingAs($user)->deleteJson('/api/admin/outbox')->assertStatus(403);

        $this->assertDatabaseHas('outbox_emails', ['id' => $row->id]);
    }

    /** حذف صف معلّق يعني أنه لن يُرسل: الطابور لا يجده بعدها إطلاقاً. */
    public function test_deleting_a_pending_row_cancels_the_send(): void
    {
        Mail::fake();
        config(['services.mailer_configured' => true]);
        $row = $this->row();

        $this->actingAs($this->admin)
            ->deleteJson("/api/admin/outbox/{$row->id}")
            ->assertOk()
            ->assertJson(['deleted' => $row->id]);

        $this->assertDatabaseMissing('outbox_emails', ['id' => $row->id]);
        $this->assertSame(0, app(SimulationEngine::class)->dispatchDue());
        Mail::assertNothingSent();
    }

    public function test_deleting_a_sent_row_removes_it_from_the_log(): void
    {
        $row = $this->row(['sent_at' => now(), 'delivery' => 'ews']);

        $this->actingAs($this->admin)
            ->deleteJson("/api/admin/outbox/{$row->id}")
            ->assertOk();

        $this->assertDatabaseMissing('outbox_emails', ['id' => $row->id]);
    }

    /**
     * الخاصية التي يقوم عليها الزر الجماعي كله: الشرط في الاستعلام لا في
     * الواجهة، فاستدعاء المسار مباشرةً لا يتجاوزه.
     */
    public function test_clearing_sent_never_touches_pending(): void
    {
        $pending = $this->row();
        $sentOne = $this->row(['sent_at' => now(), 'delivery' => 'ews']);
        $sentTwo = $this->row(['sent_at' => now(), 'delivery' => 'dry-run']);

        $this->actingAs($this->admin)
            ->deleteJson('/api/admin/outbox')
            ->assertOk()
            ->assertJson(['deleted' => 2]);

        $this->assertDatabaseHas('outbox_emails', ['id' => $pending->id]);
        $this->assertDatabaseMissing('outbox_emails', ['id' => $sentOne->id]);
        $this->assertDatabaseMissing('outbox_emails', ['id' => $sentTwo->id]);
    }

    /** حذف المتدرب يجرّ بريده معه — القيد قائم، ولا يعتمد الحذف على المرور به. */
    public function test_deleting_the_trainee_still_cascades_its_mail(): void
    {
        $row = $this->row();

        $this->actingAs($this->admin)
            ->deleteJson("/api/admin/trainees/{$row->trainee_id}")
            ->assertOk();

        $this->assertDatabaseMissing('outbox_emails', ['id' => $row->id]);
    }
}
