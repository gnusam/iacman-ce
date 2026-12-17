<?php

namespace App\Filament\Resources\Servers\RelationManagers;

use App\Filament\Resources\Resources\ResourceResource;
use App\Filament\Resources\Resources\ResourceTypes;
use App\Models\Resource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The applications that run on the server. The provider that reports them says where they run
 * (hosted_on_server_id), so this list is read-only: it follows the next collection.
 */
class HostedResourcesRelationManager extends RelationManager
{
    protected static string $relationship = 'hostedResources';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('servers.relations.hosted');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $dimmed = fn (Resource $resource): array => $resource->decommissioned_at === null ? [] : ['style' => 'opacity: 0.45'];

        return $table
            ->recordTitle(fn (Resource $resource): string => (string) ResourceResource::getRecordTitle($resource))
            ->heading(__('servers.relations.hosted'))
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
                    ->searchable(['name', 'external_id'])
                    ->extraAttributes($dimmed),
                TextColumn::make('provider.label')
                    ->label(__('resources.fields.provider'))
                    ->extraAttributes($dimmed),
            ]);
    }
}
