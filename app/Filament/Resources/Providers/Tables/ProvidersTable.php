<?php

namespace App\Filament\Resources\Providers\Tables;

use App\Models\Provider;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Database\Eloquent\Builder;

class ProvidersTable
{
    public static function configure(Table $table): Table
    {
        // A provider that is switched off is dimmed, not labelled: it reads before it is read.
        $dimmed = fn (Provider $provider): array => $provider->enabled ? [] : ['style' => 'opacity: 0.45'];

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount([
                'resources as active_resources_count' => fn (Builder $resources) => $resources->whereNull('decommissioned_at'),
            ]))
            ->defaultSort('label')
            ->columns([
                TextColumn::make('label')
                    ->label(__('providers.fields.label'))
                    ->description(fn (Provider $provider): string => $provider->key)
                    ->searchable(['label', 'key'])
                    ->sortable()
                    ->extraAttributes($dimmed),
                TextColumn::make('kind')
                    ->label(__('providers.fields.kind'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::integrationLabel($state))
                    ->sortable()
                    ->extraAttributes($dimmed),
                TextColumn::make('account')
                    ->label(__('providers.fields.account'))
                    ->placeholder('-')
                    ->searchable()
                    ->extraAttributes($dimmed),
                IconColumn::make('billable')
                    ->label(__('providers.fields.billable'))
                    ->boolean()
                    ->extraAttributes($dimmed),
                IconColumn::make('enabled')
                    ->label(__('providers.fields.enabled'))
                    ->boolean(),
                TextColumn::make('active_resources_count')
                    ->label(__('providers.fields.resources'))
                    ->numeric()
                    ->sortable()
                    ->extraAttributes($dimmed),
                TextColumn::make('last_collected_at')
                    ->label(__('providers.fields.last_collected_at'))
                    ->since()
                    ->tooltip(fn (Provider $provider): ?string => $provider->last_collected_at?->toDateTimeString())
                    ->placeholder(__('providers.never_collected'))
                    ->color(fn (Provider $provider): string => $provider->last_collected_at === null ? 'gray' : 'primary')
                    ->sortable()
                    ->extraAttributes($dimmed),
            ]);
    }

    /** The label of the installed integration the provider was collected with, else its raw kind. */
    private static function integrationLabel(string $kind): string
    {
        foreach (app(IntegrationRegistry::class)->installed() as $integration) {
            if ($integration->key() === $kind) {
                return $integration->label();
            }
        }

        return $kind;
    }
}
