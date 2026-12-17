<?php

namespace App\Filament\AvatarProviders;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Default avatar drawn locally: the initials on a dark disc, as an SVG data URI. Filament's
 * own default asks ui-avatars.com for the picture and so sends the user's name to a third
 * party on every page.
 */
class InitialsAvatarProvider implements AvatarProvider
{
    public function get(Model|Authenticatable $record): string
    {
        $initials = e($this->initials(Filament::getNameForDefaultAvatar($record)));
        $background = Color::convertToHex(FilamentColor::getColor('gray')[950] ?? Color::Gray[950]);

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            .'<rect width="64" height="64" fill="'.$background.'"/>'
            .'<text x="32" y="32" fill="#ffffff" font-family="sans-serif" font-size="26" font-weight="600" '
            .'text-anchor="middle" dominant-baseline="central">'.$initials.'</text>'
            .'</svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** First letter of the first two words, leading punctuation skipped. */
    private function initials(string $name): string
    {
        $initials = '';

        foreach (preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $letters = preg_replace('/^[^\p{L}\p{N}]+/u', '', $word);

            if (filled($letters)) {
                $initials .= mb_strtoupper(mb_substr($letters, 0, 1));
            }

            if (mb_strlen($initials) === 2) {
                break;
            }
        }

        return $initials;
    }
}
