<?php

namespace App\Filament\Resources\Resources\Tables;

use App\Filament\Resources\Resources\CostState;
use App\Filament\Resources\Resources\ResourceTypes;
use App\Models\Provider;
use App\Models\Resource;
use Filament\Forms\Components\ToggleButtons;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ResourcesTable
{
    public static function configure(Table $table): Table
    {
        // A resource the provider no longer returns is dimmed, not labelled: it reads before it is read.
        $dimmed = fn (Resource $resource): array => $resource->decommissioned_at === null ? [] : ['style' => 'opacity: 0.45'];

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('provider'))
            ->defaultSort('name')
            ->deferFilters(false)
            ->filtersFormWidth(Width::Medium)
            ->columns([
                TextColumn::make('type')
                    ->label(__('resources.fields.type'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ResourceTypes::label($state))
                    ->icon(fn (?string $state): string => ResourceTypes::icon($state))
                    ->color(fn (?string $state): string => ResourceTypes::color($state))
                    ->sortable()
                    ->extraAttributes($dimmed),
                TextColumn::make('name')
                    ->label(__('resources.fields.name'))
                    ->description(fn (Resource $resource): ?string => $resource->name !== null ? $resource->external_id : null)
                    ->placeholder(fn (Resource $resource): string => $resource->external_id)
                    ->searchable(['name', 'external_id', 'ipv4', 'ipv6'])
                    ->sortable()
                    ->extraAttributes($dimmed),
                TextColumn::make('provider.label')
                    ->label(__('resources.fields.provider'))
                    ->sortable()
                    ->extraAttributes($dimmed),
                TextColumn::make('status')
                    ->label(__('resources.fields.status'))
                    ->placeholder('-')
                    ->sortable()
                    ->extraAttributes($dimmed),
                TextColumn::make('ipv4')
                    ->label(__('resources.fields.ipv4'))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->extraAttributes($dimmed),
                TextColumn::make('monthly_cost')
                    ->label(__('resources.fields.monthly_cost'))
                    ->state(fn (Resource $resource): string => CostState::text($resource))
                    ->color(fn (Resource $resource): string => CostState::color($resource))
                    ->alignEnd()
                    ->sortable()
                    ->extraAttributes($dimmed),
                TextColumn::make('last_seen_at')
                    ->label(__('resources.fields.last_seen_at'))
                    ->since()
                    ->tooltip(fn (Resource $resource): ?string => $resource->last_seen_at?->toDateTimeString())
                    ->placeholder('-')
                    ->sortable()
                    ->extraAttributes($dimmed),
            ])
            ->filters([
                // Chips rather than a dropdown: one click per value, cumulative, and only what exists.
                Filter::make('type')
                    ->schema([
                        ToggleButtons::make('types')
                            ->label(__('resources.fields.type'))
                            ->multiple()
                            ->columns(2)
                            ->options(fn (): array => array_map(ResourceTypes::label(...), self::presentTypes()))
                            ->icons(fn (): array => array_map(ResourceTypes::icon(...), self::presentTypes()))
                            ->colors(fn (): array => array_map(ResourceTypes::color(...), self::presentTypes())),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['types'] ?? [],
                        fn (Builder $query, array $types): Builder => $query->whereIn('type', $types),
                    ))
                    ->indicateUsing(function (array $data): ?string {
                        $types = $data['types'] ?? [];

                        return $types === [] ? null : __('resources.fields.type').': '.collect($types)->map(ResourceTypes::label(...))->implode(', ');
                    }),
                Filter::make('provider')
                    ->schema([
                        ToggleButtons::make('providers')
                            ->label(__('resources.fields.provider'))
                            ->multiple()
                            ->columns(2)
                            ->options(fn (): array => Provider::query()->orderBy('label')->pluck('label', 'id')->all()),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['providers'] ?? [],
                        fn (Builder $query, array $providers): Builder => $query->whereIn('provider_id', $providers),
                    ))
                    ->indicateUsing(function (array $data): ?string {
                        $providers = $data['providers'] ?? [];

                        return $providers === [] ? null : __('resources.fields.provider').': '.Provider::query()->whereIn('id', $providers)->orderBy('label')->pluck('label')->implode(', ');
                    }),
                Filter::make('cost_unknown')
                    ->label(__('resources.filters.cost_unknown'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => CostState::unknown($query)),
                // What the dashboard counts: the figures it shows are those of the active resources.
                Filter::make('active')
                    ->label(__('resources.filters.active'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNull('decommissioned_at')),
                Filter::make('decommissioned')
                    ->label(__('resources.filters.decommissioned'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('decommissioned_at')),
            ]);
    }

    /**
     * The types that exist in the database, keyed by themselves: one chip each, none for a type
     * nothing was collected for.
     *
     * @return array<string, string>
     */
    private static function presentTypes(): array
    {
        $types = Resource::query()->whereNotNull('type')->distinct()->orderBy('type')->pluck('type')->all();

        return array_combine($types, $types);
    }
}
