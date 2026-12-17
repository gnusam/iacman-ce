<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the interface language: the signed-in user's choice, then the browser's
 * Accept-Language, then APP_LOCALE, then English.
 */
class SetLocale
{
    /** @var list<string> */
    public const SUPPORTED = ['en', 'fr', 'es'];

    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale($this->resolve($request));

        return $next($request);
    }

    private function resolve(Request $request): string
    {
        $chosen = $request->user()?->locale;
        if (is_string($chosen) && in_array($chosen, self::SUPPORTED, true)) {
            return $chosen;
        }

        // getLanguages() is ordered by the browser's preference; fr_CA counts as fr.
        foreach ($request->getLanguages() as $language) {
            $base = strtolower(substr($language, 0, 2));
            if (in_array($base, self::SUPPORTED, true)) {
                return $base;
            }
        }

        $default = config('app.locale');

        return is_string($default) && in_array($default, self::SUPPORTED, true) ? $default : 'en';
    }
}
