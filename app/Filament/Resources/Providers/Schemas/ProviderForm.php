<?php

namespace App\Filament\Resources\Providers\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ProviderForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columns(2)
                    ->schema([
                        // What the environment decided: shown, never written back.
                        TextInput::make('key')
                            ->label(__('providers.fields.key'))
                            ->disabled()
                            ->dehydrated(false),
                        TextInput::make('kind')
                            ->label(__('providers.fields.kind'))
                            ->disabled()
                            ->dehydrated(false),
                        TextInput::make('label')
                            ->label(__('providers.fields.label'))
                            ->required()
                            ->maxLength(255),
                        TextInput::make('account')
                            ->label(__('providers.fields.account'))
                            ->helperText(__('providers.help.account'))
                            ->maxLength(255),
                        Toggle::make('enabled')
                            ->label(__('providers.fields.enabled'))
                            ->helperText(__('providers.help.enabled')),
                        Toggle::make('billable')
                            ->label(__('providers.fields.billable'))
                            ->helperText(__('providers.help.billable')),
                    ]),
            ]);
    }
}
