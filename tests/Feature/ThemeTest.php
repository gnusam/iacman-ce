<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ThemeCatalog;
use Filament\Support\Colors\Color;
use Filament\Support\View\Components\ButtonComponent;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ThemeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        unset($_SERVER['APP_THEME']);

        parent::tearDown();
    }

    /** The CSS color a page gives to a Filament color name and shade, as the browser reads it. */
    private function cssColor(TestResponse $response, string $name, int $shade): ?string
    {
        preg_match('/--'.preg_quote($name, '/').'-'.$shade.':\s*([^;]+);/', $response->getContent(), $found);

        return isset($found[1]) ? trim($found[1]) : null;
    }

    /** The color a theme gives to a name and shade, as Filament writes it in the page. */
    /**
     * WCAG contrast ratio of two oklch() colors, computed here rather than by Filament, whose own
     * function approximates the sRGB curve with a power of 2.2.
     */
    private function contrastRatio(string $first, string $second): float
    {
        $luminance = function (string $color): float {
            sscanf($color, 'oklch(%f %f %f)', $lightness, $chroma, $hue);
            $a = $chroma * cos(deg2rad($hue));
            $b = $chroma * sin(deg2rad($hue));
            $long = ($lightness + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
            $medium = ($lightness - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
            $short = ($lightness - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;
            // Linear sRGB, clipped to the gamut the way a browser does.
            [$red, $green, $blue] = array_map(
                fn (float $channel): float => max(0.0, min(1.0, $channel)),
                [
                    4.0767416621 * $long - 3.3077115913 * $medium + 0.2309699292 * $short,
                    -1.2684380046 * $long + 2.6097574011 * $medium - 0.3413193965 * $short,
                    -0.0041960863 * $long - 0.7034186147 * $medium + 1.7076147010 * $short,
                ],
            );

            return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
        };

        $lighter = max($luminance($first), $luminance($second));
        $darker = min($luminance($first), $luminance($second));

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    private function themeColor(string $theme, string $name, int $shade): string
    {
        return Color::convertToOklch(config("themes.themes.{$theme}.colors.{$name}")[$shade]);
    }

    private function assertPageHasTheme(TestResponse $response, string $theme): void
    {
        $this->assertSame($this->themeColor($theme, 'primary', 600), $this->cssColor($response, 'primary', 600), "primary of {$theme}");
        $this->assertSame($this->themeColor($theme, 'gray', 500), $this->cssColor($response, 'gray', 500), "gray of {$theme}");
    }

    public function test_the_three_themes_of_the_example_differ_and_the_first_is_the_current_look(): void
    {
        $this->assertSame(['classic', 'ocean', 'orchid'], app(ThemeCatalog::class)->keys());
        $this->assertSame(Color::Indigo, config('themes.themes.classic.colors.primary'));
        $this->assertSame(Color::Zinc, config('themes.themes.classic.colors.gray'));

        $primaries = array_map(fn (string $theme): array => config("themes.themes.{$theme}.colors.primary"), ['classic', 'ocean', 'orchid']);
        $grays = array_map(fn (string $theme): array => config("themes.themes.{$theme}.colors.gray"), ['classic', 'ocean', 'orchid']);
        $this->assertCount(3, array_unique(array_map('serialize', $primaries)));
        $this->assertCount(3, array_unique(array_map('serialize', $grays)));
    }

    public function test_a_user_without_a_choice_gets_the_first_theme(): void
    {
        $response = $this->actingAs(User::factory()->make())->get('/admin')->assertOk();

        $this->assertPageHasTheme($response, 'classic');
    }

    public function test_the_choice_of_a_user_is_applied(): void
    {
        foreach (['classic', 'ocean', 'orchid'] as $theme) {
            $response = $this->actingAs(User::factory()->make(['theme' => $theme]))->get('/admin')->assertOk();

            $this->assertPageHasTheme($response, $theme);
        }
    }

    public function test_choosing_a_theme_saves_it_returns_to_the_page_and_applies_to_the_next_one(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from('/admin/somewhere')
            ->post(route('theme.update', 'ocean'))
            ->assertRedirect('/admin/somewhere');

        $this->assertSame('ocean', $user->fresh()->theme);
        $this->assertPageHasTheme($this->actingAs($user->fresh())->get('/admin')->assertOk(), 'ocean');
    }

    public function test_the_choice_is_a_post_behind_the_csrf_check_and_the_sign_in(): void
    {
        $router = app('router');
        $route = $router->getRoutes()->getByName('theme.update');
        $middleware = $router->gatherRouteMiddleware($route);

        // The framework skips the check while it runs tests: the route must carry it.
        $this->assertSame(['POST'], $route->methods());
        $this->assertContains(PreventRequestForgery::class, $middleware);
        $this->assertContains(Authenticate::class, $middleware);
        $this->get(route('theme.update', 'ocean'))->assertStatus(405);
    }

    public function test_an_unknown_theme_is_refused_and_the_choice_is_kept(): void
    {
        $user = User::factory()->create(['theme' => 'orchid']);

        $this->actingAs($user)->post('/theme/neon')->assertNotFound();
        $this->actingAs($user)->post('/theme/..%2Fclassic')->assertNotFound();

        $this->assertSame('orchid', $user->fresh()->theme);
    }

    public function test_a_guest_cannot_choose_a_theme(): void
    {
        $this->post(route('theme.update', 'ocean'))->assertRedirect('/admin/login');
    }

    public function test_app_theme_is_the_default_of_the_installation_and_of_the_login_page(): void
    {
        $_SERVER['APP_THEME'] = 'orchid';
        config(['themes' => require config_path('themes.php')]);

        $this->assertSame('orchid', config('themes.default'));
        $this->assertPageHasTheme($this->get('/admin/login')->assertOk(), 'orchid');
        $this->assertPageHasTheme($this->actingAs(User::factory()->make())->get('/admin')->assertOk(), 'orchid');
        // A choice of the user still wins.
        $this->assertPageHasTheme($this->actingAs(User::factory()->make(['theme' => 'ocean']))->get('/admin')->assertOk(), 'ocean');
    }

    public function test_without_app_theme_the_login_page_wears_the_first_theme(): void
    {
        $this->assertPageHasTheme($this->get('/admin/login')->assertOk(), 'classic');
    }

    public function test_an_unknown_app_theme_falls_back_to_the_first_theme(): void
    {
        $_SERVER['APP_THEME'] = 'removed';
        config(['themes' => require config_path('themes.php')]);

        $this->assertPageHasTheme($this->get('/admin/login')->assertOk(), 'classic');
        $this->assertPageHasTheme($this->actingAs(User::factory()->make())->get('/admin')->assertOk(), 'classic');
    }

    public function test_a_theme_removed_since_the_user_chose_it_falls_back_without_an_error(): void
    {
        $user = User::factory()->create(['theme' => 'removed']);

        $this->assertPageHasTheme($this->actingAs($user)->get('/admin')->assertOk(), 'classic');

        config(['themes.default' => 'ocean']);

        $this->assertPageHasTheme($this->actingAs($user)->get('/admin')->assertOk(), 'ocean');
    }

    public function test_two_users_with_different_themes_in_the_same_process_never_see_each_other(): void
    {
        $ocean = User::factory()->create(['theme' => 'ocean']);
        $orchid = User::factory()->create(['theme' => 'orchid']);

        $this->assertPageHasTheme($this->actingAs($ocean)->get('/admin')->assertOk(), 'ocean');
        $this->assertPageHasTheme($this->actingAs($orchid)->get('/admin')->assertOk(), 'orchid');
        $this->assertPageHasTheme($this->actingAs($ocean)->get('/admin')->assertOk(), 'ocean');

        // A guest in between, and a page without a user after the signed-in ones.
        auth()->logout();
        $this->assertPageHasTheme($this->get('/admin/login')->assertOk(), 'classic');
        $this->assertPageHasTheme($this->actingAs($orchid)->get('/admin')->assertOk(), 'orchid');
    }

    public function test_the_status_colors_do_not_change_with_the_theme_even_when_a_theme_declares_them(): void
    {
        config(['themes.themes.loud' => ['colors' => ['primary' => Color::Pink, 'gray' => Color::Gray, 'danger' => Color::Pink, 'success' => Color::Pink, 'warning' => Color::Pink, 'info' => Color::Pink]]]);
        $seen = [];

        foreach (['classic', 'ocean', 'orchid', 'loud'] as $theme) {
            $response = $this->actingAs(User::factory()->make(['theme' => $theme]))->get('/admin')->assertOk();
            $seen[$theme] = array_map(fn (string $name): ?string => $this->cssColor($response, $name, 600), ['danger', 'success', 'warning', 'info']);
        }

        $this->assertSame($seen['classic'], $seen['ocean']);
        $this->assertSame($seen['classic'], $seen['orchid']);
        $this->assertSame($seen['classic'], $seen['loud']);
        $this->assertSame(Color::convertToOklch(Color::Red[600]), $seen['classic'][0]);
        $this->assertSame(Color::convertToOklch(Color::Green[600]), $seen['classic'][1]);
    }

    public function test_a_theme_can_be_given_as_a_single_color(): void
    {
        config(['themes.themes.brand' => ['colors' => ['primary' => '#7c3aed', 'gray' => Color::Slate]]]);

        $response = $this->actingAs(User::factory()->make(['theme' => 'brand']))->get('/admin')->assertOk();

        $this->assertSame(Color::generatePalette('#7c3aed')[600], $this->cssColor($response, 'primary', 600));
    }

    public function test_the_light_and_dark_switch_of_filament_stays_with_every_theme(): void
    {
        foreach (['classic', 'ocean', 'orchid'] as $theme) {
            $this->actingAs(User::factory()->make(['theme' => $theme]))
                ->get('/admin')
                ->assertOk()
                ->assertSee('fi-theme-switcher', false)
                ->assertSee('theme: ', false);
        }
    }

    public function test_the_menu_lists_every_theme_with_its_swatches_the_active_one_marked(): void
    {
        $html = $this->actingAs(User::factory()->make(['theme' => 'ocean']))->get('/admin')->assertOk()->getContent();

        foreach (['classic', 'ocean', 'orchid'] as $theme) {
            $this->assertStringContainsString('action="'.route('theme.update', $theme).'"', $html);
        }
        $this->assertStringContainsString('Classic', $html);
        $this->assertStringContainsString('Ocean', $html);
        $this->assertStringContainsString('Orchid', $html);
        // One active entry, and it is the chosen one.
        $this->assertSame(1, substr_count($html, 'aria-current="true"'));
        preg_match('/<form[^>]*theme\/ocean[^>]*>.*?<\/form>/s', $html, $ocean);
        $this->assertStringContainsString('aria-current="true"', $ocean[0]);
        // The preview is two inline-styled swatches per theme, from the configuration.
        $this->assertStringContainsString('background: '.$this->themeColor('ocean', 'primary', 600), $html);
        $this->assertStringContainsString('background: '.$this->themeColor('ocean', 'gray', 400), $html);
        // A button of a form: reachable with the keyboard, posts with the CSRF token.
        $this->assertMatchesRegularExpression('/<form[^>]*theme\/orchid[^>]*>.*?name="_token".*?<button[^>]*type="submit"/s', $html);
    }

    public function test_the_names_of_the_themes_follow_the_language_and_an_untranslated_one_reads_well(): void
    {
        config(['themes.themes.deep_moss' => ['colors' => ['primary' => Color::Lime, 'gray' => Color::Neutral]]]);

        $this->actingAs(User::factory()->make(['locale' => 'fr']))->get('/admin')->assertOk()
            ->assertSee('Classique')
            ->assertSee("Orchid\u{E9}e")
            ->assertSee('Deep Moss');
        $this->actingAs(User::factory()->make(['locale' => 'es']))->get('/admin')->assertOk()
            ->assertSee("Cl\u{E1}sico")
            ->assertSee('Orqu')
            ->assertSee('Deep Moss');
    }

    public function test_a_malformed_theme_file_never_breaks_a_page(): void
    {
        config(['themes' => ['default' => 'x', 'themes' => ['x' => 'not an array', 'y' => ['colors' => 'nope']]]]);
        $this->assertSame([], app(ThemeCatalog::class)->keys());
        $this->assertNull(app(ThemeCatalog::class)->default());

        $this->get('/admin/login')->assertOk();
        config(['themes' => []]);
        $this->get('/admin/login')->assertOk();
        $this->actingAs(User::factory()->make(['theme' => 'x']))->get('/admin')->assertOk()->assertDontSee('/theme/');
    }

    public function test_the_text_of_a_primary_button_is_readable_in_both_modes_with_every_theme(): void
    {
        foreach (app(ThemeCatalog::class)->keys() as $theme) {
            $palette = array_map(fn (string|int $color): string|int => is_string($color) ? Color::convertToOklch($color) : $color, app(ThemeCatalog::class)->colors($theme)['primary']);
            $map = ButtonComponent::make()->getColorMap($palette);
            $shade = fn (int $key): string => $key === 0 ? 'oklch(1 0 0)' : $palette[$key];

            foreach (['', 'dark:'] as $mode) {
                foreach (['', 'hover:'] as $state) {
                    $background = $shade($map[$mode.($state ? 'hover:bg' : 'bg')]);
                    $text = $shade($map[$mode.($state ? 'hover:text' : 'text')]);

                    $this->assertGreaterThanOrEqual(
                        Color::WCAG_AA_TEXT,
                        $this->contrastRatio($background, $text),
                        "{$theme}: {$mode}{$state}button text is below 4.5:1",
                    );
                }
            }
        }
    }
}
