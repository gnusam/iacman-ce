<?php

namespace App\Filament\Resources\Clients\Schemas;

use App\Models\Client;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ClientForm
{
    public static function configure(Schema $schema): Schema
    {
        // The fields of a synchronised client are its source's: shown, never saved from here.
        $synced = fn (?Client $record): bool => $record !== null && ! $record->isManual();

        return $schema
            ->components([
                Section::make()
                    ->columns(3)
                    ->description(fn (?Client $record): ?string => $synced($record) ? __('clients.synced_notice', ['source' => $record->source]) : null)
                    ->disabled($synced)
                    ->schema([
                        TextInput::make('name')
                            ->label(__('clients.fields.name'))
                            ->required()
                            ->maxLength(255),
                        TextInput::make('email')
                            ->label(__('clients.fields.email'))
                            ->email()
                            ->maxLength(255),
                        TextInput::make('phone')
                            ->label(__('clients.fields.phone'))
                            ->tel()
                            ->maxLength(255),
                        TextInput::make('address')
                            ->label(__('clients.fields.address'))
                            ->maxLength(255),
                        TextInput::make('zip')
                            ->label(__('clients.fields.zip'))
                            ->maxLength(255),
                        TextInput::make('city')
                            ->label(__('clients.fields.city'))
                            ->maxLength(255),
                        TextInput::make('registration_number')
                            ->label(__('clients.fields.registration_number'))
                            ->maxLength(255),
                        Toggle::make('active')
                            ->label(__('clients.fields.active'))
                            ->default(true)
                            ->inline(false),
                    ]),
            ]);
    }
}
