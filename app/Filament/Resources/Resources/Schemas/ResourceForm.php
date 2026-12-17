<?php

namespace App\Filament\Resources\Resources\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/** The cost is all that is written here: the rest of the row belongs to the provider. */
class ResourceForm
{
    /** What the toggle stands for when the column is null. */
    private const NO_EXEMPTION = 'none';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('resources.sections.cost'))
                    ->description(__('resources.help.cost'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('monthly_cost')
                            ->label(__('resources.fields.monthly_cost'))
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(99999999.99)
                            ->step(0.01),
                        TextInput::make('currency')
                            ->label(__('resources.fields.currency'))
                            ->required()
                            ->length(3)
                            ->alpha()
                            ->dehydrateStateUsing(fn (?string $state): ?string => $state === null ? null : strtoupper($state)),
                        ToggleButtons::make('cost_exemption')
                            ->label(__('resources.fields.cost_exemption'))
                            ->helperText(__('resources.help.exemption'))
                            ->inline()
                            ->options([
                                self::NO_EXEMPTION => __('resources.cost.exemption.none'),
                                'internal' => __('resources.cost.exemption.internal'),
                                'included' => __('resources.cost.exemption.included'),
                                'client' => __('resources.cost.exemption.client'),
                            ])
                            ->formatStateUsing(fn (?string $state): string => $state ?? self::NO_EXEMPTION)
                            ->dehydrateStateUsing(fn (?string $state): ?string => $state === self::NO_EXEMPTION ? null : $state)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
