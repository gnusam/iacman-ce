<?php

namespace App\Filament\Resources\Resources;

use IacMan\Support\IntegrationRegistry;

/**
 * Label, icon and colour of each resource type. The types of the kernel come first; an
 * integration adds its own, or restyles one, with IntegrationContext::resourceType(). A type
 * nobody described is shown under its raw key.
 */
final class ResourceTypes
{
    /** @var array<string, array{icon: string, color: string}> */
    private const KERNEL = [
        'cloud_server' => ['icon' => 'heroicon-o-server', 'color' => 'primary'],
        'vps' => ['icon' => 'heroicon-o-server-stack', 'color' => 'primary'],
        'dedicated' => ['icon' => 'heroicon-o-cpu-chip', 'color' => 'warning'],
        'volume' => ['icon' => 'heroicon-o-circle-stack', 'color' => 'gray'],
        'primary_ip' => ['icon' => 'heroicon-o-map-pin', 'color' => 'gray'],
        'floating_ip' => ['icon' => 'heroicon-o-map-pin', 'color' => 'info'],
        'load_balancer' => ['icon' => 'heroicon-o-arrows-right-left', 'color' => 'info'],
        'certificate' => ['icon' => 'heroicon-o-shield-check', 'color' => 'success'],
        'domain' => ['icon' => 'heroicon-o-globe-alt', 'color' => 'success'],
        'zone' => ['icon' => 'heroicon-o-queue-list', 'color' => 'success'],
        'shared_hosting' => ['icon' => 'heroicon-o-cloud', 'color' => 'warning'],
        'object_storage' => ['icon' => 'heroicon-o-archive-box', 'color' => 'gray'],
        'hosted_app' => ['icon' => 'heroicon-o-rocket-launch', 'color' => 'primary'],
    ];

    /** @return array<string, string> type => label, for every type known to the kernel or to an integration */
    public static function labels(): array
    {
        $labels = [];
        foreach (array_keys(self::KERNEL) as $type) {
            $labels[$type] = __("resources.type.{$type}");
        }
        foreach (self::declared() as $type => $style) {
            $labels[$type] = __($style['labelKey']);
        }

        return $labels;
    }

    public static function label(?string $type): string
    {
        return self::labels()[$type] ?? (string) $type;
    }

    public static function icon(?string $type): string
    {
        return self::declared()[$type]['icon'] ?? self::KERNEL[$type]['icon'] ?? 'heroicon-o-cube';
    }

    public static function color(?string $type): string
    {
        return self::declared()[$type]['color'] ?? self::KERNEL[$type]['color'] ?? 'gray';
    }

    /** @return array<string, array{labelKey: string, icon: string, color: string}> */
    private static function declared(): array
    {
        return app(IntegrationRegistry::class)->resourceTypes();
    }
}
