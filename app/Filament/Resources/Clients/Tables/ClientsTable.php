<?php

namespace App\Filament\Resources\Clients\Tables;

use App\Models\Client;
use Filament\Forms\Components\ToggleButtons;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ClientsTable
{
    public static function configure(Table $table): Table
    {
        // An inactive client is dimmed, not labelled.
        $dimmed = fn (Client $client): array => $client->active ? [] : ['style' => 'opacity: 0.45'];

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount('resources'))
            ->defaultSort('name')
            ->deferFilters(false)
            ->filtersFormWidth(Width::Medium)
            ->columns([
                TextColumn::make('name')
                    ->label(__('clients.fields.name'))
                    ->description(fn (Client $client): ?string => $client->email)
                    ->searchable(['name', 'email', 'city', 'registration_number'])
                    ->sortable()
                    ->extraAttributes($dimmed),
                TextColumn::make('source')
                    ->label(__('clients.fields.source'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === Client::MANUAL ? __('clients.source.manual') : $state)
                    ->color(fn (string $state): string => $state === Client::MANUAL ? 'gray' : 'info')
                    ->sortable()
                    ->extraAttributes($dimmed),
                TextColumn::make('city')
                    ->label(__('clients.fields.city'))
                    ->placeholder('-')
                    ->toggleable()
                    ->extraAttributes($dimmed),
                TextColumn::make('registration_number')
                    ->label(__('clients.fields.registration_number'))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->extraAttributes($dimmed),
                TextColumn::make('resources_count')
                    ->label(__('clients.fields.resources'))
                    ->numeric()
                    ->sortable()
                    ->extraAttributes($dimmed),
                TextColumn::make('last_synced_at')
                    ->label(__('clients.fields.last_synced_at'))
                    ->since()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                // Chips rather than a dropdown, and only the sources that exist.
                Filter::make('source')
                    ->schema([
                        ToggleButtons::make('sources')
                            ->label(__('clients.fields.source'))
                            ->multiple()
                            ->columns(2)
                            ->options(fn (): array => collect(Client::query()->distinct()->orderBy('source')->pluck('source'))
                                ->mapWithKeys(fn (string $value): array => [$value => $value === Client::MANUAL ? __('clients.source.manual') : $value])
                                ->all()),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['sources'] ?? [],
                        fn (Builder $query, array $sources): Builder => $query->whereIn('source', $sources),
                    ))
                    ->indicateUsing(function (array $data): ?string {
                        $sources = $data['sources'] ?? [];

                        return $sources === [] ? null : __('clients.fields.source').': '.collect($sources)->map(fn (string $value): string => $value === Client::MANUAL ? __('clients.source.manual') : $value)->implode(', ');
                    }),
                Filter::make('inactive')
                    ->label(__('clients.filters.inactive'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('active', false)),
            ]);
    }
}
