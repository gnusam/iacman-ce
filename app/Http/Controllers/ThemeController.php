<?php

namespace App\Http\Controllers;

use App\Support\ThemeCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ThemeController extends Controller
{
    /** Remembers the theme of the signed-in user and returns to the page they were on. */
    public function __invoke(Request $request, ThemeCatalog $themes, string $theme): RedirectResponse
    {
        // Read from the configuration on each request: a theme that is not declared is not stored.
        abort_unless($themes->has($theme), 404);

        $request->user()->forceFill(['theme' => $theme])->save();

        return redirect()->back(fallback: '/admin');
    }
}
