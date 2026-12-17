<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Console\Commands\CreateAdmin;
use App\Http\Middleware\SetLocale;
use App\Models\User;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class UserForm
{
    /** The chip that leaves the language to the browser: stored as no choice at all. */
    public const AUTOMATIC = 'auto';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columns(3)
                    ->schema([
                        TextInput::make('name')
                            ->label(__('users.fields.name'))
                            ->required()
                            ->maxLength(255),
                        TextInput::make('email')
                            ->label(__('users.fields.email'))
                            ->email()
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        TextInput::make('password')
                            ->label(__('users.fields.password'))
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password')
                            ->required(fn (?User $record): bool => $record === null)
                            ->minLength(CreateAdmin::MINIMUM_LENGTH)
                            ->maxLength(255)
                            // Left empty on an existing account, the password is kept; the model hashes the rest.
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText(fn (?User $record): string => $record === null
                                ? __('users.help.password_new', ['length' => CreateAdmin::MINIMUM_LENGTH])
                                : __('users.help.password_keep')),
                        ToggleButtons::make('locale')
                            ->label(__('users.fields.locale'))
                            ->inline()
                            ->default(self::AUTOMATIC)
                            ->options([self::AUTOMATIC => __('users.locale.auto')] + array_combine(
                                SetLocale::SUPPORTED,
                                array_map(fn (string $locale): string => __("core.locale.{$locale}"), SetLocale::SUPPORTED),
                            ))
                            ->formatStateUsing(fn (?string $state): string => $state ?: self::AUTOMATIC)
                            ->dehydrateStateUsing(fn (?string $state): ?string => $state === self::AUTOMATIC ? null : $state)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
