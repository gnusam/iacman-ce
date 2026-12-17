<?php

namespace App\Filament\Resources\Resources;

use App\Models\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Number;

/**
 * What the cost of a resource says. An amount, when there is one; otherwise why there is none:
 * an exemption someone declared, a provider that does not bill, or nothing known yet. A missing
 * cost is never shown as zero or as free.
 */
final class CostState
{
    public const AMOUNT = 'amount';

    public const EXEMPT = 'exempt';

    public const NOT_BILLED = 'not_billed';

    public const UNKNOWN = 'unknown';

    public static function of(Resource $resource): string
    {
        return match (true) {
            $resource->monthly_cost !== null => self::AMOUNT,
            $resource->cost_exemption !== null => self::EXEMPT,
            $resource->provider?->billable === false => self::NOT_BILLED,
            default => self::UNKNOWN,
        };
    }

    public static function text(Resource $resource): string
    {
        return match (self::of($resource)) {
            self::AMOUNT => self::amount($resource),
            self::EXEMPT => __("resources.cost.exemption.{$resource->cost_exemption}"),
            self::NOT_BILLED => __('resources.cost.not_billed'),
            default => __('resources.cost.unknown'),
        };
    }

    public static function color(Resource $resource): string
    {
        return match (self::of($resource)) {
            self::AMOUNT => 'primary',
            self::UNKNOWN => 'warning',
            default => 'gray',
        };
    }

    /** `12.50 EUR`, grouped and separated the way the interface language writes numbers. */
    public static function amount(Resource $resource): string
    {
        return Number::format((float) $resource->monthly_cost, 2, locale: app()->getLocale()).' '.$resource->currency;
    }

    /**
     * Resources whose cost nobody knows: no amount, no declared exemption, and a provider that
     * is expected to bill. A dashboard counts them the same way.
     *
     * @param  Builder<\App\Models\Resource>  $query
     * @return Builder<\App\Models\Resource>
     */
    public static function unknown(Builder $query): Builder
    {
        return $query
            ->whereNull('monthly_cost')
            ->whereNull('cost_exemption')
            ->whereHas('provider', fn (Builder $provider) => $provider->where('billable', true));
    }
}
