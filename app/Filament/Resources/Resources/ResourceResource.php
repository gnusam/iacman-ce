<?php

namespace App\Filament\Resources\Resources;

use App\Filament\Resources\Resources\Pages\EditResource;
use App\Filament\Resources\Resources\Pages\ListResources;
use App\Filament\Resources\Resources\Pages\ViewResource;
use App\Filament\Resources\Resources\Schemas\ResourceForm;
use App\Filament\Resources\Resources\Schemas\ResourceInfolist;
use App\Filament\Resources\Resources\Tables\ResourcesTable;
use App\Models\Resource as ResourceModel;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What the providers return, as collected. The rows come from iacman:collect, so none is
 * created or deleted here, and only the cost can be written: everything else is the provider's.
 */
class ResourceResource extends Resource
{
    protected static ?string $model = ResourceModel::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static ?int $navigationSort = 30;

    public static function getNavigationLabel(): string
    {
        return __('resources.navigation');
    }

    public static function getModelLabel(): string
    {
        return __('resources.model');
    }

    public static function getPluralModelLabel(): string
    {
        return __('resources.plural');
    }

    /** The name is nullable at the provider: the identifier then stands for it. */
    public static function getRecordTitle(?Model $record): ?string
    {
        return $record === null ? null : ($record->name ?: $record->external_id);
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'external_id', 'ipv4', 'ipv6'];
    }

    /** @return Builder<ResourceModel> */
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with('provider');
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter([
            __('resources.fields.type') => ResourceTypes::label($record->type),
            __('resources.fields.provider') => $record->provider?->label,
            __('resources.fields.ip') => $record->ipv4 ?? $record->ipv6,
        ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return ResourceForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ResourceInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ResourcesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListResources::route('/'),
            'view' => ViewResource::route('/{record}'),
            'edit' => EditResource::route('/{record}/edit'),
        ];
    }
}
