<?php

namespace App\Support;

use App\Filament\Resources\Resources\CostState;
use App\Models\Provider;
use App\Models\Resource;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Number;

/**
 * What the dashboard counts, computed once and kept for a few minutes: the aggregates read the
 * whole inventory, and the dashboard is the page everyone lands on. Only the active resources
 * count, a decommissioned one is tallied apart. Amounts are summed per currency, never converted.
 *
 * It is dropped as soon as a resource or a provider is saved or deleted, so that a cost typed
 * by hand shows at once; the expiry covers the writes that skip the models (reconcile-gone).
 */
final class CostFigures
{
    private const KEY = 'dashboard.cost-figures';

    private const TTL = 300;

    /**
     * @return array{
     *     totals: array<string, string>,
     *     active: int,
     *     unknown: int,
     *     not_seen: int,
     *     providers: list<array{id: int, label: string, billable: bool, active: int, unknown: int, totals: array<string, string>}>
     * }
     */
    public static function get(): array
    {
        return Cache::remember(self::KEY, self::TTL, self::compute(...));
    }

    public static function forget(): void
    {
        Cache::forget(self::KEY);
    }

    /** `1,234.50 EUR`, grouped and separated the way the interface language writes numbers. */
    public static function amount(string $total, string $currency): string
    {
        return Number::format((float) $total, 2, locale: app()->getLocale()).' '.$currency;
    }

    /**
     * `12.50 EUR, 3.00 USD`, or null when nothing is priced.
     *
     * @param  array<string, string>  $totals  currency => amount
     */
    public static function text(array $totals): ?string
    {
        return $totals === [] ? null : collect($totals)->map(fn (string $total, string $currency): string => self::amount($total, $currency))->implode(', ');
    }

    /** @return array{totals: array<string, string>, active: int, unknown: int, not_seen: int, providers: list<array{id: int, label: string, billable: bool, active: int, unknown: int, totals: array<string, string>}>} */
    private static function compute(): array
    {
        $active = fn () => Resource::query()->whereNull('decommissioned_at');

        $activeByProvider = $active()->selectRaw('provider_id, count(*) as n')->groupBy('provider_id')->pluck('n', 'provider_id');
        $unknownByProvider = CostState::unknown($active())->selectRaw('provider_id, count(*) as n')->groupBy('provider_id')->pluck('n', 'provider_id');

        // Summed by the database, which does decimals exactly. A price without a currency is read as `?`.
        $priced = fn () => $active()->whereNotNull('monthly_cost');
        $currency = "coalesce(currency, '?')";

        $totals = $priced()->selectRaw("{$currency} as currency, sum(monthly_cost) as total")->groupByRaw($currency)->pluck('total', 'currency')
            ->map(fn ($total): string => (string) $total)->all();
        ksort($totals);

        $totalsByProvider = [];
        foreach ($priced()->selectRaw("provider_id, {$currency} as currency, sum(monthly_cost) as total")->groupBy('provider_id')->groupByRaw($currency)->get() as $row) {
            $totalsByProvider[$row->provider_id][$row->currency] = (string) $row->total;
        }

        $providers = Provider::query()->orderBy('label')->get(['id', 'label', 'billable'])->map(function (Provider $provider) use ($activeByProvider, $unknownByProvider, $totalsByProvider): array {
            $own = $totalsByProvider[$provider->id] ?? [];
            ksort($own);

            return [
                'id' => $provider->id,
                'label' => $provider->label,
                'billable' => $provider->billable,
                'active' => (int) ($activeByProvider[$provider->id] ?? 0),
                'unknown' => (int) ($unknownByProvider[$provider->id] ?? 0),
                'totals' => $own,
            ];
        })->all();

        return [
            'totals' => $totals,
            'active' => (int) $activeByProvider->sum(),
            'unknown' => (int) $unknownByProvider->sum(),
            'not_seen' => Resource::query()->whereNotNull('decommissioned_at')->count(),
            'providers' => $providers,
        ];
    }
}
