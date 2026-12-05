<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use RuntimeException;
use Tests\TestCase;

/**
 * The seeder must never invent an administrator password.
 *
 * It used to fall back to a value committed to this repository, which meant any
 * environment seeded without ADMIN_PASSWORD was compromised from first boot with
 * nothing in the output to say so.
 */
class SeederCredentialsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $saved = [];

    /**
     * Set or unset the credential variables for one seeding run.
     *
     * Goes through Env's repository rather than putenv() because the developer's
     * own .env supplies these values, and a test that quietly inherits them
     * would assert nothing.
     */
    private function seedWith(?string $email, ?string $password): void
    {
        $this->setEnv('ADMIN_EMAIL', $email);
        $this->setEnv('ADMIN_PASSWORD', $password);

        $this->seed(DatabaseSeeder::class);
    }

    private function setEnv(string $key, ?string $value): void
    {
        if (! array_key_exists($key, $this->saved)) {
            $this->saved[$key] = Env::getRepository()->get($key);
        }

        if ($value === null) {
            Env::getRepository()->clear($key);
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);

            return;
        }

        Env::getRepository()->set($key, $value);
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            if ($value === null || $value === false) {
                Env::getRepository()->clear($key);
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                Env::getRepository()->set($key, (string) $value);
            }
        }

        $this->saved = [];

        parent::tearDown();
    }

    public function test_seeding_without_any_credentials_fails_and_creates_nothing(): void
    {
        $this->expectException(RuntimeException::class);

        try {
            $this->seedWith(null, null);
        } finally {
            $this->assertSame(0, User::count(), 'no account may be created');
        }
    }

    public function test_failure_message_names_both_missing_variables(): void
    {
        try {
            $this->seedWith(null, null);
            $this->fail('seeding should have thrown');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ADMIN_EMAIL', $e->getMessage());
            $this->assertStringContainsString('ADMIN_PASSWORD', $e->getMessage());
        }
    }

    public function test_seeding_without_only_a_password_fails(): void
    {
        try {
            $this->seedWith('someone@example.test', null);
            $this->fail('seeding should have thrown');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ADMIN_PASSWORD', $e->getMessage());
            $this->assertSame(0, User::count());
        }
    }

    public function test_seeding_with_supplied_credentials_creates_the_admin(): void
    {
        $this->seedWith('operator@example.test', 'a-long-supplied-password');

        $admin = User::where('email', 'operator@example.test')->first();

        $this->assertNotNull($admin);
        $this->assertTrue((bool) $admin->is_admin);
    }

    public function test_the_previously_committed_password_no_longer_works(): void
    {
        $this->seedWith('operator@example.test', 'a-long-supplied-password');

        $this->post('/login', [
            'email' => 'operator@example.test',
            'password' => 'admin12345',
        ])->assertSessionHasErrors();

        $this->assertGuest();
    }
}
