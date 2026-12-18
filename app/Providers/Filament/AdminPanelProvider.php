<?php

namespace App\Providers\Filament;

use App\Filament\AvatarProviders\InitialsAvatarProvider;
use App\Http\Middleware\SetLocale;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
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
            ->colors([
                'primary' => Color::Indigo,
            ])
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->globalSearchKeyBindings(['ctrl+k', 'command+k'])
            ->userMenuItems($this->localeMenuItems())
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
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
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
