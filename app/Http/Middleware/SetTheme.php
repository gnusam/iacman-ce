<?php

namespace App\Http\Middleware;

use App\Support\ThemeCatalog;
use Closure;
use Filament\Support\Colors\ColorManager;
use Filament\Support\Facades\FilamentColor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the interface theme: the signed-in user's choice, then APP_THEME, then the first
 * theme of config/themes.php. Only the colors of Filament change, nothing is generated.
 */
class SetTheme
{
    public function __construct(private readonly ThemeCatalog $themes) {}

    public function handle(Request $request, Closure $next): Response
    {
        $theme = $this->themes->resolve($request->user()?->theme);

        if ($theme !== null) {
            $this->freshColorManager()->register($this->themes->colors($theme));
        }

        return $next($request);
    }

    /**
     * Filament keeps the colors it has registered in a manager, and caches the palettes on the
     * first read. A new manager per request, with what the panel and the plugins registered
     * replayed on it, lets this request's theme replace the previous one's in a process that
     * serves several requests.
     */
    private function freshColorManager(): ColorManager
    {
        app()->forgetInstance(ColorManager::class);
        Facade::clearResolvedInstance(ColorManager::class);

        return FilamentColor::getFacadeRoot();
    }
}
