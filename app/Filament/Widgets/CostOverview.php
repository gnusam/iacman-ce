<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Resources\ResourceResource;
use App\Support\CostFigures;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * The figures of the inventory, one card per question. Each card opens the list of resources
 * it counted, with the filters that reproduce the number. The data is cached (CostFigures),
 * so the widget does not poll: nothing here changes between two collections.
 */
class CostOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 10;

    protected ?string $pollingInterval = null;

    /** @return array<Stat> */
    protected function getStats(): array
    {
        $figures = CostFigures::get();
        $active = ['active' => ['isActive' => true]];

        $cards = [];

        foreach ($figures['totals'] as $currency => $total) {
            $cards[] = Stat::make(__('dashboard.cards.cost', ['currency' => $currency]), CostFigures::amount($total, $currency))
                ->description(__('dashboard.cards.cost_help'))
                ->color('primary')
                ->url(self::resources($active));
        }

        // A missing total says why instead of showing zero.
        if ($figures['totals'] === []) {
            $cards[] = Stat::make(__('dashboard.cards.cost_none'), '-')
                ->description(__('dashboard.cards.cost_none_help'))
                ->color('gray')
                ->url(self::resources($active));
        }

        $cards[] = Stat::make(__('dashboard.cards.active'), $figures['active'])
            ->description(__('dashboard.cards.active_help'))
            ->color('primary')
            ->url(self::resources($active));

        $cards[] = Stat::make(__('dashboard.cards.unknown'), $figures['unknown'])
            ->description(__('dashboard.cards.unknown_help'))
            ->descriptionColor($figures['unknown'] > 0 ? 'warning' : 'gray')
            ->color($figures['unknown'] > 0 ? 'warning' : 'gray')
            ->url(self::resources($active + ['cost_unknown' => ['isActive' => true]]));

        $cards[] = Stat::make(__('dashboard.cards.not_seen'), $figures['not_seen'])
            ->description(__('dashboard.cards.not_seen_help'))
            ->color('gray')
            ->url(self::resources(['decommissioned' => ['isActive' => true]]));

        return $cards;
    }

    /** @param array<string, array<string, mixed>> $filters */
    private static function resources(array $filters): string
    {
        return ResourceResource::getUrl('index', ['filters' => $filters]);
    }
}
