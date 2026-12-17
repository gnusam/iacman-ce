<?php

namespace App\Filament\Resources\Providers;

use App\Filament\Resources\Providers\Pages\EditProvider;
use App\Filament\Resources\Providers\Pages\ListProviders;
use App\Filament\Resources\Providers\Schemas\ProviderForm;
use App\Filament\Resources\Providers\Tables\ProvidersTable;
use App\Models\Provider;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The accounts the inventory is collected from. A provider comes from the environment (see
 * iacman:collect), so it is neither created nor deleted here: only what a person may want to
 * say about it is editable.
 */
class ProviderResource extends Resource
{
    protected static ?string $model = Provider::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCloud;

    protected static ?string $recordTitleAttribute = 'label';

    protected static ?int $navigationSort = 20;

    public static function getNavigationLabel(): string
    {
        return __('providers.navigation');
    }

    public static function getModelLabel(): string
    {
        return __('providers.model');
    }

    public static function getPluralModelLabel(): string
    {
        return __('providers.plural');
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['label', 'key', 'account'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter([
            __('providers.fields.key') => $record->key,
            __('providers.fields.account') => $record->account,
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
        return ProviderForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProvidersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProviders::route('/'),
            'edit' => EditProvider::route('/{record}/edit'),
        ];
    }
}
