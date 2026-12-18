<?php

namespace Tests\Feature;

use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Behind a TLS reverse proxy the application must build https URLs and send secure cookies,
 * but only on the word of a proxy listed in TRUSTED_PROXIES: anyone else could claim https,
 * another host or another client address (the key of the login rate limit).
 */
class TrustedProxiesTest extends TestCase
{
    private const FORWARDED = [
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Host' => 'iacman.example.com',
        'X-Forwarded-Port' => '443',
        // The left part is whatever the client sent, the proxy appends the address it saw.
        'X-Forwarded-For' => '192.0.2.66, 203.0.113.7',
    ];

    protected function tearDown(): void
    {
        unset($_SERVER['TRUSTED_PROXIES']);

        parent::tearDown();
    }

    private function trusting(?string $proxies): void
    {
        if ($proxies === null) {
            unset($_SERVER['TRUSTED_PROXIES']);
        } else {
            $_SERVER['TRUSTED_PROXIES'] = $proxies;
        }

        $this->refreshApplication();
    }

    private function getFrom(string $remoteAddress, string $uri): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $remoteAddress])
            ->withHeaders(self::FORWARDED)
            ->get($uri);
    }

    private function sessionCookieIsSecure(TestResponse $response): bool
    {
        $cookie = $response->getCookie(config('session.cookie'), decrypt: false);
        $this->assertNotNull($cookie);

        return $cookie->isSecure();
    }

    public function test_a_listed_proxy_makes_the_urls_https_and_the_cookies_secure(): void
    {
        $this->trusting('10.0.0.0/8, 192.0.2.1');

        $response = $this->getFrom('10.1.2.3', '/admin')
            ->assertRedirect('https://iacman.example.com/admin/login');

        $this->assertTrue($this->sessionCookieIsSecure($response));
        $this->assertSame('203.0.113.7', $this->app['request']->ip());

        // Scripts, styles, logo and favicon: an http URL on an https page is blocked as mixed
        // content, and the panel is built before the proxy is trusted.
        $page = $this->getFrom('192.0.2.1', '/admin/login')->assertOk()->getContent();
        $this->assertStringContainsString('https://iacman.example.com/', $page);
        $this->assertDoesNotMatchRegularExpression('/(?:src|href|action)="http:\/\//', $page);
        $this->assertStringNotContainsString('http://localhost', $page);
    }

    public function test_forwarded_headers_from_an_address_not_listed_are_ignored(): void
    {
        $this->trusting('10.0.0.0/8');

        $response = $this->getFrom('198.51.100.9', '/admin')
            ->assertRedirect('http://localhost/admin/login');

        $this->assertFalse($this->sessionCookieIsSecure($response));
        $this->assertSame('198.51.100.9', $this->app['request']->ip());
    }

    public function test_no_proxy_is_trusted_by_default(): void
    {
        $this->trusting(null);

        $response = $this->getFrom('10.1.2.3', '/admin')
            ->assertRedirect('http://localhost/admin/login');

        $this->assertFalse($this->sessionCookieIsSecure($response));
        $this->assertSame('10.1.2.3', $this->app['request']->ip());
    }

    public function test_a_star_trusts_the_peer_but_not_what_the_client_put_before_it(): void
    {
        $this->trusting('*');

        $response = $this->getFrom('198.51.100.9', '/admin')
            ->assertRedirect('https://iacman.example.com/admin/login');

        $this->assertTrue($this->sessionCookieIsSecure($response));
        $this->assertSame('203.0.113.7', $this->app['request']->ip());
    }
}
