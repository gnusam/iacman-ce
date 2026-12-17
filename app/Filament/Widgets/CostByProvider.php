<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Resources\ResourceResource;
use App\Support\CostFigures;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * The active resources and their cost, provider by provider. A row opens the active resources
 * of that provider. Read from the cached figures, hence no query of its own and no polling.
 */
class CostByProvider extends TableWidget
{
    protected static ?int $sort = 20;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        // A provider with nothing active is dimmed, not labelled.
        $dimmed = fn (array $record): array => $record['active'] === 0 ? ['style' => 'opacity: 0.45'] : [];

        return $table
            ->heading(__('dashboard.by_provider.heading'))
            ->records(fn (): array => CostFigures::get()['providers'])
            ->paginated(false)
            ->recordUrl(fn (array $record): string => ResourceResource::getUrl('index', ['filters' => [
                'provider' => ['providers' => [(string) $record['id']]],
                'active' => ['isActive' => true],
            ]]))
            ->emptyStateHeading(__('dashboard.by_provider.empty'))
            ->columns([
                TextColumn::make('label')
                    ->label(__('resources.fields.provider'))
                    ->extraAttributes($dimmed),
                TextColumn::make('active')
                    ->label(__('dashboard.by_provider.active'))
                    ->numeric()
                    ->extraAttributes($dimmed),
                TextColumn::make('cost')
                    ->label(__('dashboard.by_provider.cost'))
                    ->state(fn (array $record): string => CostFigures::text($record['totals']) ?? match (true) {
                        ! $record['billable'] => __('resources.cost.not_billed'),
                        $record['active'] === 0 => '-',
                        default => __('dashboard.cards.cost_none'),
                    })
                    ->color(fn (array $record): string => $record['totals'] === [] ? 'gray' : 'primary')
                    ->alignEnd()
                    ->extraAttributes($dimmed),
                TextColumn::make('unknown')
                    ->label(__('dashboard.by_provider.unknown'))
                    ->state(fn (array $record): string => $record['unknown'] > 0 ? (string) $record['unknown'] : '-')
                    ->color(fn (array $record): string => $record['unknown'] > 0 ? 'warning' : 'gray')
                    ->alignEnd()
                    ->extraAttributes($dimmed),
            ]);
    }
}
