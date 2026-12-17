<?php

namespace App\Filament\Resources\Servers\RelationManagers;

use App\Filament\Resources\Resources\CostState;
use App\Filament\Resources\Resources\ResourceResource;
use App\Filament\Resources\Resources\ResourceTypes;
use App\Filament\Resources\Servers\ServerCost;
use App\Models\Resource;
use Filament\Actions\AttachAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DetachAction;
use Filament\Actions\DetachBulkAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** The resources the server is made of: attached and detached by hand, or by iacman:link-servers. */
class ResourcesRelationManager extends RelationManager
{
    protected static string $relationship = 'resources';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('servers.relations.resources');
    }

    public function table(Table $table): Table
    {
        $dimmed = fn (Resource $resource): array => $resource->decommissioned_at === null ? [] : ['style' => 'opacity: 0.45'];

        return $table
            ->recordTitle(fn (Resource $resource): string => (string) ResourceResource::getRecordTitle($resource))
            ->heading(__('servers.relations.resources'))
            ->description(fn (): string => __('servers.fields.cost').': '.(ServerCost::text($this->getOwnerRecord()->load('resources')) ?? __('servers.cost.none')))
            ->modifyQueryUsing(fn ($query) => $query->with('provider'))
            ->columns([
                TextColumn::make('type')
                    ->label(__('resources.fields.type'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ResourceTypes::label($state))
                    ->icon(fn (?string $state): string => ResourceTypes::icon($state))
                    ->color(fn (?string $state): string => ResourceTypes::color($state))
                    ->extraAttributes($dimmed),
                TextColumn::make('name')
                    ->label(__('resources.fields.name'))
                    ->placeholder(fn (Resource $resource): string => $resource->external_id)
                    ->searchable(['name', 'external_id', 'ipv4', 'ipv6'])
                    ->extraAttributes($dimmed),
                TextColumn::make('provider.label')
                    ->label(__('resources.fields.provider'))
                    ->extraAttributes($dimmed),
                TextColumn::make('monthly_cost')
                    ->label(__('resources.fields.monthly_cost'))
                    ->state(fn (Resource $resource): string => CostState::text($resource))
                    ->color(fn (Resource $resource): string => CostState::color($resource))
                    ->alignEnd()
                    ->extraAttributes($dimmed),
            ])
            ->headerActions([
                AttachAction::make()
                    ->preloadRecordSelect()
                    ->recordSelectSearchColumns(['name', 'external_id', 'ipv4', 'ipv6']),
            ])
            ->recordActions([
                DetachAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DetachBulkAction::make(),
                ]),
            ]);
    }
}
