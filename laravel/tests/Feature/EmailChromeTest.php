<?php

namespace Tests\Feature;

use App\Mail\CharacterEmail;
use App\Models\OutboxEmail;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailChromeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    public function test_guest_and_non_admin_are_blocked(): void
    {
        $this->getJson('/api/admin/email-chrome')->assertStatus(401);
        $this->putJson('/api/admin/email-chrome', [])->assertStatus(401);

        $user = User::factory()->create();
        $this->actingAs($user)->getJson('/api/admin/email-chrome')->assertStatus(403);
        $this->actingAs($user)->putJson('/api/admin/email-chrome', [])->assertStatus(403);
    }

    public function test_rejects_overlong_field(): void
    {
        $this->actingAs($this->admin)
            ->putJson('/api/admin/email-chrome', ['email_subject_prefix' => str_repeat('x', 121)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email_subject_prefix');
    }

    public function test_empty_header_falls_back_to_default(): void
    {
        Setting::putChrome(['email_header' => '']);

        $this->assertSame(
            Setting::CHROME_DEFAULTS['email_header'],
            Setting::chromeValues()['email_header'],
        );
    }

    public function test_subject_prefix_applied_exactly_once(): void
    {
        Setting::putChrome(['email_subject_prefix' => '[تدريب]']);

        $mission = new OutboxEmail(['subject' => 'قضية جديدة', 'from_name' => 'خالد', 'body' => 'نص', 'kind' => 'mission']);
        $this->assertSame('[تدريب] قضية جديدة', (new CharacterEmail($mission))->envelope()->subject);

        // already-prefixed subject is not double-prefixed
        $reply = new OutboxEmail(['subject' => '[تدريب] رد', 'from_name' => 'خالد', 'body' => 'نص', 'kind' => 'reply']);
        $this->assertSame('[تدريب] رد', (new CharacterEmail($reply))->envelope()->subject);
    }

    public function test_no_prefix_leaves_subject_unchanged(): void
    {
        $item = new OutboxEmail(['subject' => 'قضية جديدة', 'from_name' => 'خالد', 'body' => 'نص', 'kind' => 'mission']);
        $this->assertSame('قضية جديدة', (new CharacterEmail($item))->envelope()->subject);
    }
}
