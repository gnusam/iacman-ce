<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\Filament\AdminPanelProvider;
use Filament\Forms\Components\Select;
use Filament\Panel;
use Filament\Tables\Filters\SelectFilter;
use IacMan\Support\IntegrationRegistry;
use IacMan\Support\PanelResources;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Tests\Fixtures\FakeIntegration;
use Tests\Fixtures\KernelFixtureResource;
use Tests\Fixtures\ReplacementFixtureResource;
use Tests\TestCase;

class PanelExtensionTest extends TestCase
{
    /** Whether FAKE_TOKEN is set when the application is created: the panel is built once. */
    private bool $fakeConfigured = false;

    protected function tearDown(): void
    {
        unset($_SERVER['FAKE_TOKEN']);

        parent::tearDown();
    }

    /**
     * The integration is tagged like a package would, before the providers boot, and the
     * variable is set before the panel is built.
     */
    public function createApplication(): Application
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';

        if ($this->fakeConfigured) {
            $_SERVER['FAKE_TOKEN'] = 'a-value';
        } else {
            unset($_SERVER['FAKE_TOKEN']);
        }

        $app->register(new class($app) extends ServiceProvider
        {
            public function register(): void
            {
                $this->app->tag([FakeIntegration::class], IntegrationRegistry::TAG);
            }
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function test_the_plugin_page_of_a_configured_integration_answers_200(): void
    {
        $this->restartWith(configured: true);

        $this->actingAs(User::factory()->make())
            ->get('/admin/fake-plugin')
            ->assertOk()
            ->assertSee('Fake plugin page');
    }

    public function test_the_plugin_page_of_an_unconfigured_integration_answers_404(): void
    {
        $this->restartWith(configured: false);

        $this->actingAs(User::factory()->make())
            ->get('/admin/fake-plugin')
            ->assertNotFound();
    }

    public function test_the_login_page_shows_the_form_and_no_third_party_button(): void
    {
        $body = $this->get('/admin/login')->assertOk()->getContent();

        $this->assertStringContainsString('</html>', $body);
        $this->assertStringContainsString('type="password"', $body);
        $this->assertSame(1, preg_match_all('/type="submit"/', $body), 'one submit button, the sign-in one');
        $this->assertDoesNotMatchRegularExpression('/sign in with|oauth|socialite|google|github/i', $body);
    }

    public function test_the_panel_carries_the_brand_and_the_search_shortcut(): void
    {
        $panel = (new AdminPanelProvider($this->app))->panel(Panel::make());

        $this->assertSame('IaCMan', $panel->getBrandName());
        $this->assertContains('ctrl+k', $panel->getGlobalSearchKeyBindings());
        $this->assertFileExists(public_path('logo.svg'));
    }

    public function test_replace_resource_substitutes_a_kernel_resource(): void
    {
        $this->restartWith(configured: true);

        $provider = new class($this->app) extends AdminPanelProvider
        {
            protected function kernelResources(): array
            {
                return [KernelFixtureResource::class];
            }
        };

        $resources = $provider->panel(Panel::make())->getResources();

        $this->assertSame([ReplacementFixtureResource::class], $resources);
    }

    public function test_a_kernel_resource_nobody_replaced_stays(): void
    {
        $this->assertSame([KernelFixtureResource::class], PanelResources::apply([KernelFixtureResource::class], []));
    }

    public function test_a_replacement_aimed_at_an_unknown_resource_is_ignored(): void
    {
        $this->assertSame(
            [KernelFixtureResource::class],
            PanelResources::apply([KernelFixtureResource::class], ['Gone\\Resource' => ReplacementFixtureResource::class]),
        );
    }

    public function test_a_replacement_that_is_not_a_resource_is_refused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('is not a Filament resource');

        PanelResources::apply([KernelFixtureResource::class], [KernelFixtureResource::class => \stdClass::class]);
    }

    public function test_discovery_finds_resource_classes_only(): void
    {
        $this->assertSame(
            [KernelFixtureResource::class, ReplacementFixtureResource::class],
            PanelResources::discover(__DIR__.'/../Fixtures', 'Tests\\Fixtures'),
        );
        $this->assertSame([], PanelResources::discover(__DIR__.'/does-not-exist', 'Nowhere'));
    }

    public function test_selects_are_not_native(): void
    {
        $this->assertFalse(Select::make('field')->isNative());
        $this->assertFalse(SelectFilter::make('filter')->isNative());
    }

    private function restartWith(bool $configured): void
    {
        $this->fakeConfigured = $configured;
        $this->refreshApplication();
    }
}
