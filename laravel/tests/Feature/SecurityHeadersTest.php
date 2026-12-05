<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The publicly observable response surface, per contracts/http-surface.md.
 *
 * Header assertions cannot prove the pages still work under the policy — that is
 * the browser smoke test in quickstart.md § US5, and it is required.
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_five_security_headers_are_present(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader(
            'Strict-Transport-Security',
            'max-age=31536000; includeSubDomains'
        );
        $this->assertNotNull($response->headers->get('Content-Security-Policy'));
    }

    public function test_csp_locks_down_the_dangerous_directives(): void
    {
        $csp = $this->get('/login')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringContainsString("base-uri 'self'", $csp);
        $this->assertStringContainsString("form-action 'self'", $csp);

        // Script must never be allowed inline or via eval.
        $scriptSrc = collect(explode('; ', $csp))
            ->first(fn ($d) => str_starts_with($d, 'script-src'));

        $this->assertStringNotContainsString("'unsafe-inline'", $scriptSrc);
        $this->assertStringNotContainsString("'unsafe-eval'", $scriptSrc);
        $this->assertStringContainsString("'nonce-", $scriptSrc);
    }

    public function test_the_nonce_changes_on_every_response(): void
    {
        $first = $this->get('/login')->headers->get('Content-Security-Policy');
        $second = $this->get('/login')->headers->get('Content-Security-Policy');

        $this->assertNotSame($first, $second, 'a reused nonce is no nonce at all');
    }

    public function test_the_inline_ziggy_manifest_carries_the_page_nonce(): void
    {
        // The atomic half of the CSP change: without this the policy blocks the
        // route manifest and every page loses navigation.
        $response = $this->get('/login');
        $csp = $response->headers->get('Content-Security-Policy');
        $html = $response->getContent();

        preg_match("/'nonce-([^']+)'/", $csp, $matches);
        $nonce = $matches[1] ?? null;

        $this->assertNotNull($nonce);

        // Ziggy writes the full object on its first call in a process and a
        // merge statement afterwards, so match either form.
        preg_match('/<script[^>]*>[^<]*Ziggy[^<]*<\/script>/', $html, $script);

        $this->assertNotEmpty($script, 'the Ziggy manifest script should be present');
        $this->assertStringContainsString('nonce="'.$nonce.'"', $script[0]);
    }

    public function test_csp_can_be_disabled_without_losing_the_other_headers(): void
    {
        config(['security.csp_enabled' => false]);

        $response = $this->get('/login');

        $this->assertNull($response->headers->get('Content-Security-Policy'));
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_route_manifest_excludes_developer_and_storage_routes(): void
    {
        $html = $this->get('/login')->getContent();

        preg_match('/const Ziggy=(.*?);?<\/script>/s', $html, $matches);
        $manifest = $matches[1] ?? $html;

        $this->assertStringNotContainsString('"dev.login"', $manifest);
        $this->assertStringNotContainsString('"dev.panel"', $manifest);
        $this->assertStringNotContainsString('"storage.local"', $manifest);
        $this->assertStringNotContainsString('"storage.local.upload"', $manifest);
        $this->assertStringNotContainsString('"sanctum.csrf-cookie"', $manifest);
    }

    public function test_the_manifest_still_contains_routes_the_frontend_uses(): void
    {
        // `except` rather than `only` so this stays true as routes are added.
        $html = $this->get('/login')->getContent();

        $this->assertStringContainsString('"login"', $html);
        $this->assertStringContainsString('"dashboard"', $html);
    }

    public function test_untrusted_origin_receives_no_wildcard_grant(): void
    {
        $response = $this->getJson('/api/admin/status', [
            'Origin' => 'https://evil.example.com',
        ]);

        $this->assertNotSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame(
            'https://evil.example.com',
            $response->headers->get('Access-Control-Allow-Origin')
        );
    }

    public function test_cors_does_not_advertise_credential_sharing(): void
    {
        $response = $this->get('/sanctum/csrf-cookie', [
            'Origin' => 'https://evil.example.com',
        ]);

        $this->assertNotSame(
            'true',
            $response->headers->get('Access-Control-Allow-Credentials')
        );
    }
}
