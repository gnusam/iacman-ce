<?php

use Filament\Support\Colors\Color;

/*
|--------------------------------------------------------------------------
| Interface themes
|--------------------------------------------------------------------------
|
| A theme is a key and the Filament colors it gives to the panel. `primary` (buttons, links,
| active items) and `gray` (surfaces, text, borders) are the two that matter; a value is a
| palette (`Color::Indigo`) or a single color (`'#6366f1'`, from which Filament derives the
| palette). The success, warning, danger and info colors keep their meaning whatever the
| theme: they are ignored here. Light and dark mode are independent of the theme.
|
| To add a theme, add an entry: the key is what users choose and what APP_THEME names. Its
| label is read from `lang/<locale>/core.php` (`theme.names.<key>`) and falls back to the
| key, capitalised. A user who has not chosen a theme, or whose theme has been removed since,
| gets APP_THEME; the first theme is the one used when APP_THEME is unset or unknown.
|
| A button is painted with the 600 shade of `primary` and hovered with the 500, under white text
| when that is readable: both must reach 4.5:1, which of the stock palettes only Indigo does.
| `$darker` gives the same hue, a few shades deeper. ThemeTest checks the buttons of every theme.
|
*/

$darker = function (array $palette, int $steps): array {
    $colors = array_values($palette);

    return array_combine(array_keys($palette), array_map(fn (int $index): string => $colors[min($index + $steps, count($colors) - 1)], array_keys($colors)));
};

return [
    // Theme of a session without a choice of its own, the sign-in page included.
    'default' => env('APP_THEME'),

    'themes' => [
        'classic' => [
            'colors' => ['primary' => Color::Indigo, 'gray' => Color::Zinc],
        ],
        'ocean' => [
            'colors' => ['primary' => $darker(Color::Teal, 2), 'gray' => Color::Slate],
        ],
        'orchid' => [
            'colors' => ['primary' => $darker(Color::Fuchsia, 1), 'gray' => Color::Stone],
        ],
    ],
];
