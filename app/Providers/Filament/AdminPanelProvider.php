<?php

namespace App\Providers\Filament;

use App\Filament\AvatarProviders\InitialsAvatarProvider;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SetTheme;
use App\Support\ThemeCatalog;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Widgets\AccountWidget;
use IacMan\Support\IntegrationRegistry;
use IacMan\Support\PanelResources;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    /**
     * Filament calls this lazily, once every provider has registered, and the registry boots
     * the active integrations on first use: the plugins and replaced resources of an
     * integration are known by the time the panel is built.
     */
    public function panel(Panel $panel): Panel
    {
        $registry = $this->app->make(IntegrationRegistry::class);

        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->brandName('IaCMan')
            // Closures: the panel is built before TrustProxies runs, an URL made now would stay
            // http behind a TLS proxy and the browser would block it as mixed content.
            ->brandLogo(fn (): string => asset('logo.svg'))
            ->brandLogoHeight('2rem')
            ->favicon(fn (): string => asset('logo.svg'))
            // The colors are those of the theme, registered per request by SetTheme.
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->globalSearchKeyBindings(['ctrl+k', 'command+k'])
            ->userMenuItems([...$this->themeMenuItems(), ...$this->localeMenuItems()])
            ->resources(PanelResources::apply($this->kernelResources(), $registry->replacements()))
            ->plugins($registry->plugins())
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                SetLocale::class,
                SetTheme::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            // A Livewire update does not replay the panel middleware, only these: the colors
            // computed while it renders are those of the theme of the page.
            ->persistentMiddleware([SetTheme::class])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }

    /**
     * The "Theme" entry: every theme with a preview of its colors, each posting to theme.update.
     * Nothing is listed when config/themes.php declares no theme.
     *
     * @return array<string, Action>
     */
    protected function themeMenuItems(): array
    {
        return [
            'theme' => Action::make('theme')
                ->label(fn (): string => __('core.theme.menu'))
                ->view('filament.theme-menu')
                ->viewData(function (): array {
                    $themes = app(ThemeCatalog::class);
                    $active = $themes->resolve(auth()->user()?->theme);

                    return ['themes' => array_map(fn (string $key): array => [
                        'key' => $key,
                        'label' => $themes->label($key),
                        'swatches' => $themes->swatches($key),
                        'active' => $key === $active,
                    ], $themes->keys())];
                })
                ->visible(fn (): bool => app(ThemeCatalog::class)->keys() !== []),
        ];
    }

    /**
     * One entry per language, each posting to locale.update. The current language is marked
     * with a check.
     *
     * @return list<Action>
     */
    protected function localeMenuItems(): array
    {
        return array_map(
            fn (string $locale): Action => Action::make("locale-{$locale}")
                ->label(fn (): string => __("core.locale.{$locale}"))
                ->icon(fn (): ?string => app()->getLocale() === $locale ? 'heroicon-o-check' : 'heroicon-o-language')
                ->url(fn (): string => route('locale.update', $locale))
                ->postToUrl(),
            SetLocale::SUPPORTED,
        );
    }

    /** @return list<class-string<\Filament\Resources\Resource>> */
    protected function kernelResources(): array
    {
        return PanelResources::discover(app_path('Filament/Resources'), 'App\Filament\Resources');
    }
}
