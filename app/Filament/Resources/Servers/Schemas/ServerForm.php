<?php

namespace App\Filament\Resources\Servers\Schemas;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ServerForm
{
    /** The values the column carries, and the colour that reads each at a glance. */
    public const LIFECYCLE_COLORS = [
        'active' => 'success',
        'to_decommission' => 'warning',
        'archived' => 'gray',
        'terminated' => 'gray',
    ];

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columns(3)
                    ->schema([
                        TextInput::make('name')
                            ->label(__('servers.fields.name'))
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        TextInput::make('hostname')
                            ->label(__('servers.fields.hostname'))
                            ->maxLength(255),
                        TextInput::make('reverse_dns')
                            ->label(__('servers.fields.reverse_dns'))
                            ->maxLength(255),
                        TextInput::make('os')
                            ->label(__('servers.fields.os'))
                            ->maxLength(255),
                        TextInput::make('service_type')
                            ->label(__('servers.fields.service_type'))
                            ->maxLength(255),
                        DatePicker::make('decommission_at')
                            ->label(__('servers.fields.decommission_at'))
                            ->native(false),
                        ToggleButtons::make('lifecycle')
                            ->label(__('servers.fields.lifecycle'))
                            ->inline()
                            ->required()
                            ->default('active')
                            ->options(array_combine(
                                array_keys(self::LIFECYCLE_COLORS),
                                array_map(fn (string $value): string => __("servers.lifecycle.{$value}"), array_keys(self::LIFECYCLE_COLORS)),
                            ))
                            ->colors(self::LIFECYCLE_COLORS)
                            ->columnSpanFull(),
                        Textarea::make('ports_services')
                            ->label(__('servers.fields.ports_services'))
                            ->rows(3)
                            ->columnSpan(1),
                        Textarea::make('notes')
                            ->label(__('servers.fields.notes'))
                            ->rows(3)
                            ->columnSpan(2),
                    ]),
            ]);
    }
}
