<?php

namespace App\Filament\Resources\Servers\Tables;

use App\Filament\Resources\Servers\Schemas\ServerForm;
use App\Filament\Resources\Servers\ServerCost;
use App\Models\Server;
use Filament\Forms\Components\ToggleButtons;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ServersTable
{
    /** A server that is archived or terminated is dimmed, not labelled. */
    private const LIVE = ['active', 'to_decommission'];

    public static function configure(Table $table): Table
    {
        $dimmed = fn (Server $server): array => in_array($server->lifecycle, self::LIVE, true) ? [] : ['style' => 'opacity: 0.45'];

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('resources:id,monthly_cost,currency,decommissioned_at')
                ->withCount(['resources as active_resources_count' => fn (Builder $resources) => $resources->whereNull('decommissioned_at')]))
            ->defaultSort('name')
            ->deferFilters(false)
            ->filtersFormWidth(Width::Medium)
            ->columns([
                TextColumn::make('name')
                    ->label(__('servers.fields.name'))
                    ->description(fn (Server $server): ?string => $server->hostname !== $server->name ? $server->hostname : null)
                    ->searchable(['name', 'hostname', 'reverse_dns'])
                    ->sortable()
                    ->extraAttributes($dimmed),
                TextColumn::make('lifecycle')
                    ->label(__('servers.fields.lifecycle'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __("servers.lifecycle.{$state}"))
                    ->color(fn (string $state): string => ServerForm::LIFECYCLE_COLORS[$state] ?? 'gray')
                    ->sortable(),
                TextColumn::make('os')
                    ->label(__('servers.fields.os'))
                    ->placeholder('-')
                    ->toggleable()
                    ->extraAttributes($dimmed),
                TextColumn::make('service_type')
                    ->label(__('servers.fields.service_type'))
                    ->placeholder('-')
                    ->toggleable()
                    ->extraAttributes($dimmed),
                TextColumn::make('active_resources_count')
                    ->label(__('servers.fields.resources'))
                    ->numeric()
                    ->sortable()
                    ->extraAttributes($dimmed),
                TextColumn::make('cost')
                    ->label(__('servers.fields.cost'))
                    ->state(fn (Server $server): string => ServerCost::text($server) ?? __('servers.cost.none'))
                    ->color(fn (Server $server): string => ServerCost::totals($server) === [] ? 'gray' : 'primary')
                    ->alignEnd()
                    ->extraAttributes($dimmed),
                TextColumn::make('decommission_at')
                    ->label(__('servers.fields.decommission_at'))
                    ->date()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                // Chips rather than a dropdown, and only the cycles that exist.
                Filter::make('lifecycle')
                    ->schema([
                        ToggleButtons::make('lifecycles')
                            ->label(__('servers.fields.lifecycle'))
                            ->multiple()
                            ->columns(2)
                            ->options(fn (): array => collect(Server::query()->distinct()->orderBy('lifecycle')->pluck('lifecycle'))
                                ->mapWithKeys(fn (string $value): array => [$value => __("servers.lifecycle.{$value}")])
                                ->all())
                            ->colors(ServerForm::LIFECYCLE_COLORS),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['lifecycles'] ?? [],
                        fn (Builder $query, array $lifecycles): Builder => $query->whereIn('lifecycle', $lifecycles),
                    ))
                    ->indicateUsing(function (array $data): ?string {
                        $lifecycles = $data['lifecycles'] ?? [];

                        return $lifecycles === [] ? null : __('servers.fields.lifecycle').': '.collect($lifecycles)->map(fn (string $value): string => __("servers.lifecycle.{$value}"))->implode(', ');
                    }),
            ]);
    }
}
