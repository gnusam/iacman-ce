<?php

namespace IacMan\Support;

/**
 * Builds the `raw` column of a collected resource from a whitelist of fields, so that what the
 * API happens to return next to the inventory data (environment, passwords, tokens) is never
 * copied in the first place. RawRedactor stays the second filter, for what a whitelisted field
 * may still carry.
 *
 * A path is dot separated: `server_type.name` copies that one entry, keeping its place in the
 * tree. `*` stands for every element of a list: `private_net.*.ip`. A path that ends on an
 * array copies the whole array, so name it only when everything in it is inventory data.
 * A field the payload does not have is left out.
 */
final class PickFields
{
    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $paths
     * @return array<array-key, mixed>
     */
    public static function from(array $data, array $paths): array
    {
        $picked = [];

        foreach ($paths as $path) {
            self::copy($data, explode('.', $path), $picked);
        }

        return $picked;
    }

    /**
     * @param  array<array-key, mixed>  $source
     * @param  list<string>  $segments
     * @param  array<array-key, mixed>  $target
     */
    private static function copy(array $source, array $segments, array &$target): void
    {
        $segment = array_shift($segments);

        if ($segment === '*') {
            if (! array_is_list($source)) {
                return;
            }

            foreach ($source as $index => $item) {
                if ($segments === []) {
                    $target[$index] = $item;
                } elseif (is_array($item)) {
                    $target[$index] ??= [];
                    self::copy($item, $segments, $target[$index]);
                }
            }

            return;
        }

        if (! array_key_exists($segment, $source)) {
            return;
        }

        if ($segments === []) {
            $target[$segment] = $source[$segment];

            return;
        }

        if (! is_array($source[$segment])) {
            return;
        }

        $child = $target[$segment] ?? [];
        self::copy($source[$segment], $segments, $child);

        if ($child !== []) {
            $target[$segment] = $child;
        }
    }
}
