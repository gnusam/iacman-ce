<?php

namespace App\Filament\Resources\Resources\Schemas;

use App\Filament\Resources\Resources\CostState;
use App\Filament\Resources\Resources\ResourceTypes;
use App\Models\Resource;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use IacMan\Support\RawRedactor;
use Illuminate\Support\Facades\Lang;

class ResourceInfolist
{
    /** Shown as text, never as markup: the provider's strings are not ours. */
    private const CODE_STYLE = 'white-space: pre-wrap; word-break: break-all; font-family: monospace; font-size: 0.8rem';

    public static function configure(Schema $schema): Schema
    {
        $dimmed = fn (Resource $resource): array => $resource->decommissioned_at === null ? [] : ['style' => 'opacity: 0.45'];

        return $schema
            ->components([
                Section::make(__('resources.sections.identity'))
                    ->columns(4)
                    ->columnSpanFull()
                    ->extraAttributes($dimmed)
                    ->schema([
                        TextEntry::make('type')
                            ->label(__('resources.fields.type'))
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => ResourceTypes::label($state))
                            ->icon(fn (?string $state): string => ResourceTypes::icon($state))
                            ->color(fn (?string $state): string => ResourceTypes::color($state)),
                        TextEntry::make('name')
                            ->label(__('resources.fields.name'))
                            ->placeholder('-'),
                        TextEntry::make('provider.label')
                            ->label(__('resources.fields.provider')),
                        TextEntry::make('external_id')
                            ->label(__('resources.fields.external_id'))
                            ->copyable(),
                        TextEntry::make('status')
                            ->label(__('resources.fields.status'))
                            ->placeholder('-'),
                        TextEntry::make('region')
                            ->label(__('resources.fields.region'))
                            ->placeholder('-'),
                        TextEntry::make('ipv4')
                            ->label(__('resources.fields.ipv4'))
                            ->placeholder('-')
                            ->copyable(),
                        TextEntry::make('ipv6')
                            ->label(__('resources.fields.ipv6'))
                            ->placeholder('-')
                            ->copyable(),
                        TextEntry::make('hostedOnServer.name')
                            ->label(__('resources.fields.hosted_on'))
                            ->placeholder('-'),
                        TextEntry::make('servers.name')
                            ->label(__('resources.fields.servers'))
                            ->badge()
                            ->placeholder('-')
                            ->columnSpan(3),
                    ]),
                Section::make(__('resources.sections.cost'))
                    ->columns(4)
                    ->columnSpanFull()
                    ->extraAttributes($dimmed)
                    ->schema([
                        TextEntry::make('monthly_cost')
                            ->label(__('resources.fields.monthly_cost'))
                            ->state(fn (Resource $resource): string => CostState::text($resource))
                            ->color(fn (Resource $resource): string => CostState::color($resource)),
                        TextEntry::make('cost_source')
                            ->label(__('resources.fields.cost_source'))
                            ->formatStateUsing(fn (?string $state): string => Lang::has("resources.cost.source.{$state}") ? __("resources.cost.source.{$state}") : (string) $state)
                            ->badge()
                            ->placeholder('-'),
                        TextEntry::make('cost_observed_at')
                            ->label(__('resources.fields.cost_observed_at'))
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('cost_period_end')
                            ->label(__('resources.fields.cost_period_end'))
                            ->date()
                            ->placeholder('-'),
                    ]),
                Section::make(__('resources.sections.history'))
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('first_seen_at')
                            ->label(__('resources.fields.first_seen_at'))
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('last_seen_at')
                            ->label(__('resources.fields.last_seen_at'))
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('decommissioned_at')
                            ->label(__('resources.fields.decommissioned_at'))
                            ->dateTime()
                            ->color('danger')
                            ->placeholder('-'),
                    ]),
                Section::make(__('resources.sections.specs'))
                    ->columnSpanFull()
                    ->collapsed()
                    ->schema([
                        TextEntry::make('specs')
                            ->hiddenLabel()
                            ->state(fn (Resource $resource): string => self::json($resource->specs))
                            ->extraAttributes(['style' => self::CODE_STYLE]),
                    ]),
                Section::make(__('resources.sections.raw'))
                    ->description(__('resources.help.raw'))
                    ->columnSpanFull()
                    ->collapsed()
                    ->schema([
                        TextEntry::make('raw')
                            ->hiddenLabel()
                            ->state(fn (Resource $resource): string => self::json($resource->raw))
                            ->extraAttributes(['style' => self::CODE_STYLE]),
                    ]),
            ]);
    }

    /** Whatever is stored goes through the redactor again before it is displayed. */
    private static function json(?array $payload): string
    {
        $redacted = RawRedactor::redact($payload ?? []);

        return $redacted === [] ? '-' : json_encode($redacted, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
