<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class LocaleController extends Controller
{
    /** Remembers the language of the signed-in user and returns to the page they were on. */
    public function __invoke(Request $request, string $locale): RedirectResponse
    {
        $request->user()->forceFill(['locale' => $locale])->save();

        return redirect()->back(fallback: '/admin');
    }
}
