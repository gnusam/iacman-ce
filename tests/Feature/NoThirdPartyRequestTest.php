<?php

namespace Tests\Feature;

use App\Filament\AvatarProviders\InitialsAvatarProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The panel must never make the browser (or the server) talk to a host that is not the
 * application: no avatar service, no web font, no CDN.
 */
class NoThirdPartyRequestTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Hosts a page asks the browser to load something from: src, href (not plain links), action
     * and CSS url() or @import. xmlns declarations and text that merely mentions a URL do not
     * count.
     *
     * @return list<string>
     */
    private function externalHosts(string $html): array
    {
        $references = [];

        preg_match_all('/<(?:script|img|source|iframe|video|audio|embed|input|form)\b[^>]*?\s(?:src|action)="([^"]+)"/i', $html, $found);
        $references = array_merge($references, $found[1]);

        preg_match_all('/<link\b[^>]*?\shref="([^"]+)"/i', $html, $found);
        $references = array_merge($references, $found[1]);

        preg_match_all('/url\(\s*[\'"]?([^\'")\s]+)/i', $html, $found);
        $references = array_merge($references, $found[1]);

        preg_match_all('/@import\s+(?:url\()?[\'"]?([^\'")\s;]+)/i', $html, $found);
        $references = array_merge($references, $found[1]);

        $own = parse_url(config('app.url'), PHP_URL_HOST);
        $hosts = [];

        foreach ($references as $reference) {
            $reference = html_entity_decode($reference);
            $host = str_starts_with($reference, '//')
                ? parse_url('http:'.$reference, PHP_URL_HOST)
                : (preg_match('#^https?://#i', $reference) ? parse_url($reference, PHP_URL_HOST) : null);

            if ($host !== null && $host !== $own && $host !== 'localhost') {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }

    public function test_the_login_page_loads_nothing_from_another_host(): void
    {
        $html = $this->get('/admin/login')->assertOk()->getContent();

        $this->assertSame([], $this->externalHosts($html));
        $this->assertStringNotContainsString('fonts.bunny.net', $html);
        $this->assertStringNotContainsString('fonts.googleapis.com', $html);
    }

    public function test_the_panel_loads_nothing_from_another_host(): void
    {
        $user = User::factory()->create(['name' => 'Ada Lovelace']);

        $html = $this->actingAs($user)->get('/admin')->assertOk()->getContent();

        $this->assertSame([], $this->externalHosts($html));
        $this->assertStringNotContainsString('ui-avatars.com', $html);
        $this->assertStringContainsString('data:image/svg+xml;base64,', $html, 'the avatar is drawn locally');
    }

    public function test_the_avatar_is_an_svg_data_uri_with_the_initials_and_nothing_else_to_fetch(): void
    {
        $uri = (new InitialsAvatarProvider)->get(User::factory()->make(['name' => 'ada king-lovelace']));

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $uri);

        $svg = base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);

        $this->assertIsString($svg);
        $this->assertNotFalse(simplexml_load_string($svg), 'well-formed SVG');
        $this->assertStringContainsString('>AK</text>', $svg);
        $this->assertSame(0, preg_match('/(href|src)=|url\(/', $svg), 'the image references no resource');
    }

    public function test_the_avatar_escapes_the_name_and_skips_leading_punctuation(): void
    {
        $provider = new InitialsAvatarProvider;

        $svg = base64_decode(substr($provider->get(User::factory()->make(['name' => '[SYSTEM] <b>x'])), 26), true);

        $this->assertNotFalse(simplexml_load_string($svg), 'markup in a name cannot break the image');
        $this->assertStringNotContainsString('<b>', $svg);

        $svg = base64_decode(substr($provider->get(User::factory()->make(['name' => '[SYSTEM] Admin'])), 26), true);

        $this->assertStringContainsString('>SA</text>', $svg);
    }
}
