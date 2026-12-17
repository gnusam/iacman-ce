<?php

namespace IacMan\Support;

use Filament\Resources\Resource;

/**
 * The Filament resources of the admin panel: those of the kernel, found by scanning its
 * directory, with the ones an active integration replaced swapped for their replacement.
 * Filament's own discovery cannot be used because it registers every class it finds.
 */
final class PanelResources
{
    /**
     * Resource classes under a directory, the namespace being the one the directory maps to.
     *
     * @return list<class-string<\Filament\Resources\Resource>>
     */
    public static function discover(string $directory, string $namespace): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen(rtrim($directory, '/')) + 1, -4);
            $class = rtrim($namespace, '\\').'\\'.str_replace('/', '\\', $relative);

            if (class_exists($class) && is_subclass_of($class, Resource::class) && (new \ReflectionClass($class))->isInstantiable()) {
                $classes[] = $class;
            }
        }
        sort($classes);

        return $classes;
    }

    /**
     * Swaps each replaced resource for its replacement, in place. A replacement aimed at a
     * resource the kernel does not have is ignored: the kernel may have renamed it, and the
     * panel must still start.
     *
     * @param  list<class-string<\Filament\Resources\Resource>>  $kernelResources
     * @param  array<string, string>  $replacements  kernel resource class => replacement class
     * @return list<class-string<\Filament\Resources\Resource>>
     */
    public static function apply(array $kernelResources, array $replacements): array
    {
        foreach ($replacements as $kernel => $replacement) {
            if (! is_subclass_of($replacement, Resource::class)) {
                throw new \LogicException("{$replacement} replaces {$kernel} but is not a Filament resource.");
            }
        }

        return array_values(array_unique(array_map(
            fn (string $resource): string => $replacements[$resource] ?? $resource,
            $kernelResources,
        )));
    }
}
