<?php

namespace Tests\Feature;

use App\Http\Middleware\DevAuth;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The panel's reachability matrix, per contracts/http-surface.md §5.
 *
 * Routes are registered at boot from config, so each test re-boots the
 * application with the environment it wants — that is how the real deployment
 * behaves too.
 */
class DevPanelExposureTest extends TestCase
{
    use RefreshDatabase;

    private const DEV_EMAIL = 'dev@example.test';

    private const DEV_PASSWORD = 'a-long-developer-password';

    /** @var array<string, mixed>|null */
    private ?array $overrides = null;

    /**
     * Boot the application with a given panel configuration.
     *
     * The panel's routes are registered during bootstrap, so the config has to be
     * right before providers boot. Setting an environment variable does not work:
     * re-bootstrapping re-reads .env, which clobbers it straight back — and .env
     * ships DEV_PANEL_ENABLED=false. Injecting config immediately after
     * LoadConfiguration and before BootProviders is the correct seam, and it makes
     * the test independent of whatever the developer's .env happens to contain.
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../../bootstrap/app.php';

        if ($this->overrides !== null) {
            $overrides = $this->overrides;

            $app->afterBootstrapping(
                LoadConfiguration::class,
                fn ($app) => $app['config']->set($overrides)
            );
        }

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    private function boot(array $config = []): void
    {
        $this->overrides = $config + [
            'services.dev.panel_enabled' => false,
            'services.dev.allowlist' => [],
            'services.dev.idle_minutes' => 30,
            'services.dev.email' => self::DEV_EMAIL,
            'services.dev.password_hash' => Hash::make(self::DEV_PASSWORD),
        ];

        $this->refreshApplication();
    }

    private function signIn(): void
    {
        $this->post('/dev/login', [
            'email' => self::DEV_EMAIL,
            'password' => self::DEV_PASSWORD,
        ])->assertOk();
    }

    // --- Disabled by default -------------------------------------------------

    public function test_panel_routes_are_not_registered_by_default(): void
    {
        $this->boot();

        $this->get('/dev')->assertNotFound();
        $this->get('/dev/login')->assertNotFound();
        $this->getJson('/dev/api/env')->assertNotFound();
        $this->getJson('/dev/api/logs')->assertNotFound();
        $this->postJson('/dev/api/deploy')->assertNotFound();
        $this->postJson('/dev/api/restart-agent')->assertNotFound();
    }

    public function test_the_dev_route_names_do_not_exist_when_disabled(): void
    {
        $this->boot();

        $this->assertFalse(Route::has('dev.login'));
        $this->assertFalse(Route::has('dev.panel'));
    }

    // --- Allowlist -----------------------------------------------------------

    public function test_a_caller_outside_the_allowlist_gets_no_sign_in_form(): void
    {
        $this->boot([
            'services.dev.panel_enabled' => true,
            'services.dev.allowlist' => ['203.0.113.7'],
        ]);

        // 404 rather than 403 — a 403 would confirm the panel is here.
        $this->get('/dev/login')->assertNotFound();
        $this->get('/dev')->assertNotFound();
    }

    public function test_a_caller_inside_the_allowlist_reaches_the_sign_in_form(): void
    {
        $this->boot([
            'services.dev.panel_enabled' => true,
            'services.dev.allowlist' => ['127.0.0.1'],
        ]);

        $this->get('/dev/login')->assertOk();
    }

    public function test_an_empty_allowlist_means_no_address_restriction(): void
    {
        $this->boot(['services.dev.panel_enabled' => true, 'services.dev.allowlist' => []]);

        $this->get('/dev/login')->assertOk();
    }

    // --- Enabled behaviour ---------------------------------------------------

    public function test_api_requires_authentication_when_enabled(): void
    {
        $this->boot(['services.dev.panel_enabled' => true]);

        $this->getJson('/dev/api/env')->assertUnauthorized();
    }

    public function test_valid_credentials_grant_access(): void
    {
        $this->boot(['services.dev.panel_enabled' => true]);

        $this->signIn();

        $this->get('/dev')->assertOk();
    }

    public function test_wrong_credentials_are_refused(): void
    {
        $this->boot(['services.dev.panel_enabled' => true]);

        $this->postJson('/dev/login', [
            'email' => self::DEV_EMAIL,
            'password' => 'not-the-password',
        ])->assertStatus(422);
    }

    public function test_an_idle_session_must_sign_in_again(): void
    {
        $this->boot(['services.dev.panel_enabled' => true, 'services.dev.idle_minutes' => 30]);

        $this->signIn();
        $this->get('/dev')->assertOk();

        // Push last-seen beyond the idle window.
        session(['dev_auth_seen' => now()->subMinutes(31)->timestamp]);

        $this->getJson('/dev/api/env')->assertUnauthorized();
    }

    public function test_a_session_presented_from_another_address_is_refused(): void
    {
        $this->boot(['services.dev.panel_enabled' => true]);

        $this->signIn();
        $this->get('/dev')->assertOk();

        session(['dev_auth_ip' => '198.51.100.9']);

        $this->getJson('/dev/api/env')->assertUnauthorized();
    }

    public function test_a_session_presented_from_another_client_is_refused(): void
    {
        $this->boot(['services.dev.panel_enabled' => true]);

        $this->signIn();
        $this->get('/dev')->assertOk();

        session(['dev_auth_ua' => hash('sha256', 'some-other-browser')]);

        $this->getJson('/dev/api/env')->assertUnauthorized();
    }

    public function test_a_legacy_unbound_session_is_refused(): void
    {
        $this->boot(['services.dev.panel_enabled' => true]);

        // What a pre-change session looked like: the bare boolean and nothing else.
        session(['dev_auth' => true]);

        $this->getJson('/dev/api/env')->assertUnauthorized();
    }

    public function test_an_authenticated_admin_still_cannot_reach_the_panel(): void
    {
        $this->boot(['services.dev.panel_enabled' => true]);

        // Not persisted: re-booting the application above discards the in-memory
        // database, and DevAuth only asks whether a user is authenticated.
        $admin = new \App\Models\User(['name' => 'Admin', 'email' => 'a@example.test']);
        $admin->id = 1;
        $admin->is_admin = true;

        $this->actingAs($admin)->get('/dev')->assertForbidden();
    }

    // --- Guards: things the audit was wrong about, which must not change -----

    public function test_the_dev_login_throttle_is_still_in_place(): void
    {
        $this->boot(['services.dev.panel_enabled' => true]);

        $route = collect(Route::getRoutes())->first(
            fn ($r) => $r->uri() === 'dev/login' && in_array('POST', $r->methods(), true)
        );

        $this->assertNotNull($route);
        $this->assertContains('throttle:10,1', $route->gatherMiddleware());
    }

    public function test_csrf_middleware_is_still_on_the_web_group(): void
    {
        // The audit claimed CSRF protection was missing. It is not, and adding it
        // a second time would break authentication. Asserted so nobody "fixes" it.
        //
        // The middleware short-circuits while running tests, so this checks that
        // it is registered rather than trying to trigger it. Behaviour was
        // verified against the live host: POST /login and POST /dev/login without
        // a token both return 419.
        $this->boot(['services.dev.panel_enabled' => true]);

        // Laravel 13 names it PreventRequestForgery (formerly ValidateCsrfToken).
        $this->assertContains(
            \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
            app('router')->getMiddlewareGroups()['web']
        );

        // And the panel's own routes really are in that group.
        $route = collect(Route::getRoutes())->first(
            fn ($r) => $r->uri() === 'dev/login' && in_array('POST', $r->methods(), true)
        );

        $this->assertContains('web', $route->gatherMiddleware());
    }

    public function test_the_user_agent_fingerprint_does_not_store_the_raw_value(): void
    {
        $request = \Illuminate\Http\Request::create('/dev', 'GET', server: [
            'HTTP_USER_AGENT' => 'Mozilla/5.0 SomethingIdentifiable',
        ]);

        $fingerprint = DevAuth::fingerprint($request);

        $this->assertSame(64, strlen($fingerprint));
        $this->assertStringNotContainsString('SomethingIdentifiable', $fingerprint);
    }
}
