<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The Secure cookie flag must follow whether TLS actually exists.
 *
 * Keying it on APP_ENV=production took the live site down: the host had no
 * certificate, browsers discarded the Secure session cookie sent over HTTP, and
 * every login returned 419 because there was no session for CSRF to match
 * against. These tests pin the corrected behaviour.
 */
class SessionCookieSecurityTest extends TestCase
{
    private function secureFor(?string $appUrl, ?string $override = null): bool
    {
        // Mirrors config/session.php's expression.
        if ($override !== null) {
            return filter_var($override, FILTER_VALIDATE_BOOLEAN);
        }

        return str_starts_with((string) $appUrl, 'https://');
    }

    public function test_plain_http_deployment_does_not_get_secure_cookies(): void
    {
        $this->assertFalse($this->secureFor('http://simadminzco.coursinity.com'));
    }

    public function test_https_deployment_gets_secure_cookies_automatically(): void
    {
        $this->assertTrue($this->secureFor('https://simadminzco.coursinity.com'));
    }

    public function test_an_unset_app_url_does_not_break_sign_in(): void
    {
        $this->assertFalse($this->secureFor(null));
    }

    public function test_an_explicit_override_still_wins(): void
    {
        $this->assertTrue($this->secureFor('http://example.test', 'true'));
        $this->assertFalse($this->secureFor('https://example.test', 'false'));
    }

    public function test_config_matches_the_current_app_url(): void
    {
        $expected = str_starts_with((string) config('app.url'), 'https://');

        // Only meaningful when SESSION_SECURE_COOKIE is not explicitly set.
        if (env('SESSION_SECURE_COOKIE') === null) {
            $this->assertSame($expected, (bool) config('session.secure'));
        } else {
            $this->assertIsBool((bool) config('session.secure'));
        }
    }

    public function test_the_shipped_defaults_are_the_secure_ones(): void
    {
        // Asserts what config/session.php ships, not what this machine's .env
        // resolves to — an explicit .env value legitimately overrides both, and a
        // test that depended on the local environment would pass or fail by
        // accident. (That is how the dev-panel tests broke in CI.)
        $source = file_get_contents(config_path('session.php'));

        $this->assertStringContainsString("env('SESSION_ENCRYPT', true)", $source);
        $this->assertStringContainsString("str_starts_with((string) env('APP_URL'), 'https://')", $source);
        $this->assertStringNotContainsString("env('APP_ENV') === 'production'", $source);
    }
}
