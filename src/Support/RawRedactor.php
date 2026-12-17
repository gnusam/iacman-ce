<?php

namespace IacMan\Support;

/**
 * Cleans a provider payload before it is stored in the `raw` column: an API sometimes
 * returns application environment variables or credentials next to the inventory data.
 */
final class RawRedactor
{
    private const SENSITIVE_KEY = '/pass|secret|token|key|credential|auth|env|user_data|private/i';

    private const MAX_BYTES = 65536;

    /**
     * Removes, at any depth, every entry whose key looks sensitive, then caps the encoded
     * size: top-level entries that no longer fit are dropped and `_truncated` is set.
     *
     * @param  array<array-key, mixed>  $raw
     * @return array<array-key, mixed>
     */
    public static function redact(array $raw): array
    {
        $clean = self::strip($raw);

        if (self::size($clean) <= self::MAX_BYTES) {
            return $clean;
        }

        $kept = [];
        foreach ($clean as $key => $value) {
            $kept[$key] = $value;
            if (self::size($kept) > self::MAX_BYTES - 32) {
                unset($kept[$key]);
                break;
            }
        }
        $kept['_truncated'] = true;

        return $kept;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function strip(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY, $key) === 1) {
                continue;
            }
            $out[$key] = is_array($value) ? self::strip($value) : $value;
        }

        return $out;
    }

    /** @param  array<array-key, mixed>  $data */
    private static function size(array $data): int
    {
        return strlen((string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
