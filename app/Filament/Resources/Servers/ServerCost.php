<?php

namespace App\Filament\Resources\Servers;

use App\Models\Server;
use Illuminate\Support\Number;

/**
 * What a logical server costs: the sum of the monthly cost of the active resources it is made of,
 * one total per currency, never converted. A resource without a cost adds nothing, and says so
 * elsewhere (its own screen) rather than counting as zero here.
 */
final class ServerCost
{
    /**
     * Whole cents, so that adding twelve prices cannot drift.
     *
     * @return array<string, int> currency => cents, the currencies in alphabetical order
     */
    public static function totals(Server $server): array
    {
        $totals = [];

        foreach ($server->resources as $resource) {
            if ($resource->decommissioned_at !== null || $resource->monthly_cost === null) {
                continue;
            }
            $totals[$resource->currency] = ($totals[$resource->currency] ?? 0) + (int) round((float) $resource->monthly_cost * 100);
        }
        ksort($totals);

        return $totals;
    }

    /** `12.50 EUR, 3.00 USD`, or null when no active resource has a cost. */
    public static function text(Server $server): ?string
    {
        $totals = self::totals($server);

        if ($totals === []) {
            return null;
        }

        return implode(', ', array_map(
            fn (string $currency, int $cents): string => Number::format($cents / 100, 2, locale: app()->getLocale()).' '.$currency,
            array_keys($totals),
            $totals,
        ));
    }
}
