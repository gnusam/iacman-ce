<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use RefreshDatabase;

    private const LOGIN_EN = 'Sign in';

    private const LOGIN_FR = 'Connectez-vous';

    private const LOGIN_ES = 'Entre a su cuenta';

    /** The page language, read from the lang attribute of the html element. */
    private function pageLanguage(TestResponse $response): ?string
    {
        preg_match('/<html[^>]*\slang="([^"]+)"/', $response->getContent(), $found);

        return $found[1] ?? null;
    }

    public function test_the_menu_names_each_language_in_itself_whatever_the_interface_language(): void
    {
        foreach (['en', 'fr', 'es'] as $locale) {
            $this->actingAs(User::factory()->make(['locale' => $locale]))
                ->get('/admin')
                ->assertOk()
                ->assertSee('English')
                // Escapes: the public scan keeps accented letters out of the code.
                ->assertSee("Fran\u{E7}ais")
                ->assertSee("Espa\u{F1}ol")
                ->assertDontSee('French')
                ->assertDontSee('Anglais')
                ->assertDontSee("Ingl\u{E9}s");
        }
    }

    public function test_a_user_with_the_spanish_locale_sees_the_page_in_spanish(): void
    {
        $user = User::factory()->make(['locale' => 'es']);

        $this->assertSame('es', $this->pageLanguage($this->actingAs($user)->get('/admin')->assertOk()));
    }

    public function test_the_login_page_follows_the_browser_language(): void
    {
        $this->withHeaders(['Accept-Language' => 'es-ES,es;q=0.9,en;q=0.8'])->get('/admin/login')->assertOk()->assertSee(self::LOGIN_ES);
    }

    public function test_the_browser_language_applies_without_a_user_preference(): void
    {
        $this->withHeaders(['Accept-Language' => 'fr'])->get('/admin/login')->assertOk()->assertSee(self::LOGIN_FR);
        $this->withHeaders(['Accept-Language' => 'fr-CA,en;q=0.5'])->get('/admin/login')->assertOk()->assertSee(self::LOGIN_FR);
    }

    public function test_the_first_supported_language_of_the_browser_wins(): void
    {
        $this->withHeaders(['Accept-Language' => 'de,es;q=0.8,fr;q=0.5'])->get('/admin/login')->assertOk()->assertSee(self::LOGIN_ES);
    }

    public function test_an_unknown_language_gives_english(): void
    {
        $this->withHeaders(['Accept-Language' => 'de-DE,ja;q=0.8'])->get('/admin/login')->assertOk()->assertSee(self::LOGIN_EN);
        $this->get('/admin/login')->assertOk()->assertSee(self::LOGIN_EN);
    }

    public function test_app_locale_applies_when_the_browser_has_no_supported_language(): void
    {
        config(['app.locale' => 'fr']);

        $this->withHeaders(['Accept-Language' => 'de'])->get('/admin/login')->assertOk()->assertSee(self::LOGIN_FR);
        $this->get('/admin/login')->assertOk()->assertSee(self::LOGIN_FR);
    }

    public function test_the_browser_beats_app_locale(): void
    {
        config(['app.locale' => 'fr']);

        $this->withHeaders(['Accept-Language' => 'es'])->get('/admin/login')->assertOk()->assertSee(self::LOGIN_ES);
    }

    public function test_an_unsupported_app_locale_gives_english(): void
    {
        config(['app.locale' => 'de']);

        $this->get('/admin/login')->assertOk()->assertSee(self::LOGIN_EN);
    }

    public function test_the_user_preference_beats_the_browser(): void
    {
        $user = User::factory()->make(['locale' => 'fr']);

        $response = $this->actingAs($user)->withHeaders(['Accept-Language' => 'es'])->get('/admin')->assertOk();

        $this->assertSame('fr', $this->pageLanguage($response));
    }

    public function test_an_unsupported_stored_locale_is_ignored(): void
    {
        $user = User::factory()->make(['locale' => 'xx']);

        $response = $this->actingAs($user)->withHeaders(['Accept-Language' => 'fr'])->get('/admin')->assertOk();

        $this->assertSame('fr', $this->pageLanguage($response));
    }

    public function test_choosing_a_language_saves_it_and_returns_to_the_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from('/admin/somewhere')
            ->post(route('locale.update', 'es'))
            ->assertRedirect('/admin/somewhere');

        $this->assertSame('es', $user->fresh()->locale);
    }

    public function test_an_unknown_language_is_refused(): void
    {
        $user = User::factory()->create(['locale' => 'fr']);

        $this->actingAs($user)->post('/locale/de')->assertNotFound();
        $this->assertSame('fr', $user->fresh()->locale);
    }

    public function test_a_guest_cannot_choose_a_language(): void
    {
        $this->post(route('locale.update', 'es'))->assertRedirect('/admin/login');
    }
}
