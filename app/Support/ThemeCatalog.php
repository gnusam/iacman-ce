<?php

namespace App\Support;

use Filament\Support\Colors\Color;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * The interface themes declared in config/themes.php. Stateless: every call reads the
 * configuration, so nothing a request chose can reach the next one.
 */
class ThemeCatalog
{
    /** Colors a theme cannot change: a status keeps its meaning whatever the theme. */
    private const STATUS_COLORS = ['success', 'warning', 'danger', 'info'];

    /** @return list<string> */
    public function keys(): array
    {
        $themes = config('themes.themes');

        if (! is_array($themes)) {
            return [];
        }

        return array_values(array_map('strval', array_keys(array_filter($themes, fn (mixed $theme): bool => is_array($theme) && is_array($theme['colors'] ?? null)))));
    }

    public function has(?string $key): bool
    {
        return $key !== null && in_array($key, $this->keys(), true);
    }

    /** The theme of the installation (APP_THEME), or the first one when it is unset or unknown. */
    public function default(): ?string
    {
        $configured = config('themes.default');

        if (is_string($configured) && $this->has($configured)) {
            return $configured;
        }

        return $this->keys()[0] ?? null;
    }

    /** The theme to apply: the choice when it still exists, the default otherwise. */
    public function resolve(?string $chosen): ?string
    {
        return $this->has($chosen) ? $chosen : $this->default();
    }

    /**
     * The Filament colors of a theme, status colors left out.
     *
     * @return array<string, array<int | string, string | int> | string>
     */
    public function colors(string $key): array
    {
        $colors = $this->has($key) ? config("themes.themes.{$key}.colors") : [];

        return array_diff_key($colors, array_flip(self::STATUS_COLORS));
    }

    /** The translated name of a theme, or its key made readable when nobody translated it. */
    public function label(string $key): string
    {
        return Lang::has("core.theme.names.{$key}") ? __("core.theme.names.{$key}") : Str::headline($key);
    }

    /**
     * Two swatches for the menu: the primary color and the gray of a theme, as CSS colors.
     *
     * @return list<string>
     */
    public function swatches(string $key): array
    {
        $swatches = [];

        foreach (['primary' => 600, 'gray' => 400] as $name => $shade) {
            $palette = $this->colors($key)[$name] ?? null;
            $palette = is_string($palette) ? Color::generatePalette($palette) : $palette;
            $color = is_array($palette) ? ($palette[$shade] ?? null) : null;

            if (is_string($color) && ($color = Str::sanitizeCssColor($color)) !== null) {
                $swatches[] = $color;
            }
        }

        return $swatches;
    }
}
