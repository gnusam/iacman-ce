<?php

namespace App\Filament\Resources\Users\Tables;

use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->label(__('users.fields.name'))
                    ->description(fn ($record): ?string => $record->getKey() === Filament::auth()->id() ? __('users.you') : null)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label(__('users.fields.email'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('locale')
                    ->label(__('users.fields.locale'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? __('users.locale.auto') : __("core.locale.{$state}"))
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label(__('users.fields.created_at'))
                    ->date()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ]);
    }
}
