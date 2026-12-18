<?php

namespace IacMan\Support;

/**
 * Cleans a provider payload before it is stored in the `raw` column: an API sometimes
 * returns application environment variables or credentials next to the inventory data.
 *
 * Names are checked first (an entry called `password` is dropped), then every value, because
 * a secret also hides in a name/value pair, a connection URL, a command line or a JSON kept
 * as a string. When in doubt the value is masked: `raw` is a convenience copy, the inventory
 * itself lives in the other columns. This stays a list of what is known to be dangerous, so a
 * collector should still build `raw` from the fields it needs rather than pass everything.
 */
final class RawRedactor
{
    private const MASK = '***';

    private const MAX_BYTES = 65536;

    /**
     * Words that announce a secret, wherever they sit in a name: apiToken, DB_PASSWORD, x-auth-user.
     * The short ones only as a word of their own: root_pw, db-mdp (a label or tag typed by hand).
     */
    private const WORDS = 'pass|pwd|secret|token|key|credential|auth|env|user[_-]?data|private|cookie|session|bearer|jwt|dsn|webhook|signature|variable|cloud[_-]?init|build[_-]?args|conn(?:ection)?[_-]?str|(?<![a-z])(?:t?otp|pw|mdp)(?![a-z])';

    /** Inventory data in spite of the word `private`. */
    private const PRIVATE_ADDRESS = '/^private_?(?:net|networks?|ips?|ipv[46]|address(?:es)?)$/i';

    private const ENV_VARIABLE = '/^[A-Z][A-Z0-9]*_[A-Z0-9_]*$/';

    private const UPPERCASE_NAME = '/^[A-Z][A-Z0-9_]+$/';

    /** Entries that name their neighbour: {name: DB_PASSWORD, value: ...}. */
    private const NAME_SLOT = '/name$|^(?:key|variable|var|field|label|title|header|param(?:eter)?|property|attribute|slug|identifier|id|k|n)$/i';

    /** Entries that may describe their neighbour: {type: password, value: ...}, {filePath: .env, content: ...}. */
    private const HINT_SLOT = '/^(?:type|kind|file|(?:file_?|mount_?)?path)$/i';

    /** Masked unless it is plainly harmless: value, defaultValue, env_value. */
    private const VALUE_SLOT = '/value|^vals?$|^v$|^plain_?text$/i';

    /** Too common to be masked everywhere, masked next to a suspicious name. */
    private const LOOSE_VALUE_SLOT = '/^(?:contents?|data|default|text|body)$/i';

    /** Under these names a long random string is an identifier. */
    private const IDENTIFIER = '/(?:^|[_-])(?:id|uuid|sha\d*|digest|commit|fingerprint|checksum|etag)$|[a-z](?:Id|ID|Uuid|Sha|Digest|Commit|Fingerprint)$/';

    /** One match is enough to mask the whole string: cutting out only the secret would need its exact end. */
    private const SECRET_TEXT = [
        // password=..., "api_key": "...", Authorization: ..., <password>... (*** is ours)
        '/(?:'.self::WORDS.')[\w.\-\[\]]{0,64}[\\\\"\']{0,4}\s{0,8}(?:[=>]|:(?=[\s\\\\"\'\[{]))\s{0,8}(?!\*{3}(?:[&#]|$))\S/i',
        // password:... without a space; other words would catch host:port and image:tag
        '/(?:pass(?:word|wd|phrase|e)?|pwd|secret|token|(?<![a-z])(?:key|pw|mdp)|(?:api|access|private)[_-]?key|credentials?|authorization):\S/i',
        // the password is ... and password ..., told from "password manager" by a digit
        '/\b(?:pass(?:word|wd|phrase|e)|pwd|sshpass\s+-p)\s+(?:is\s+)?(?=\S{0,256}\d)\S{6}/i',
        // a name/value pair inside a text that is not valid JSON
        '/["\']val(?:ue)?\\\\?["\']\s*:|\bvalue=["\']/i',
        // anything=... at the start, ANY_VARIABLE=... and ANY_VARIABLE: ... anywhere
        '/^\s*[\w.\-]++\s*=\s*\S/',
        '/(?<![A-Za-z0-9_])[A-Z][A-Z0-9_]++=(?!\*{3}(?:[&#]|$))[^\s=]/',
        '/(?<![A-Za-z0-9_])[A-Z][A-Z0-9]*+_[A-Z0-9_]*+["\']?\s*:\s*\S/',
        // command lines: --requirepass ..., -u user:..., mysql -p...
        '/(?<!\S)-{1,2}[\w\-]{0,64}(?:'.self::WORDS.')[\w\-]{0,64}\s+\S/i',
        '/(?<!\S)(?:-u|--user)[\s=]*[^\s:]+:\S/',
        '/\b(?:mysql|mariadb)\w{0,16}\s(?:\S+\s+){0,16}?-p[^\s\d]/i',
        // credentials in a URL inside a longer text, and user:password@host without a scheme
        '~://(?!\*{3}@)\S*@~',
        '~(?<![\w/.])[\w.+\-]{1,64}:(?!//)[^\s@"\']{1,256}@(?!sha256:)~',
        // Authorization values without their header name
        '/\bBearer\s+\S/i',
        '/\b[Bb]asic\s+(?=[A-Za-z0-9+\/=]*(?:[a-z][A-Z]|\d|=))[A-Za-z0-9+\/]{8,}/',
        // PEM, the same in base64, PuTTY keys
        '/-----BEGIN|LS0tLS1CRUdJTi|PuTTY-User-Key-File/',
        // password hashes
        '/\$(?:1|2[abxy]|5|6|7|y|apr1|argon2\w{0,2}|pbkdf2[\w\-]*)\$\S/',
        // tokens recognised by their shape: JWT, then the prefixes of well-known services
        '/\beyJ[\w\-]{10,}\.[\w\-]{4,}/',
        '/(?<![A-Za-z0-9])(?:(?:[spr]k_(?:live|test)|whsec|github_pat|dckr_pat|do[opr]_v1|shp(?:at|ca|pa|ss)|gh[pousr])_|gl(?:pat|oas|dt|rt|cbt|ptt|ft|imt|soat|agent)-|xox[a-z]-|xapp-|hv[sbr]\.|ya29\.|AIza)[\w\-]{12,}/',
        '/(?<![A-Za-z0-9])(?:A[KS]IA[0-9A-Z]{16}|SG\.[\w\-]{16,}\.|AGE-SECRET-KEY-|npm_\w{30,}|bot\d{6,}:)/',
        // URLs that are a credential by themselves
        '~hooks\.slack\.com/|/webhooks?/\S~i',
    ];

    /**
     * Removes, at any depth, every entry whose key looks sensitive, masks every value that
     * looks like a secret, then caps the encoded size: top-level entries that no longer fit
     * are dropped and `_truncated` is set. Redacting twice gives the same result.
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
        if (array_is_list($data)) {
            return self::stripList($data);
        }

        $masked = self::pairValues($data);
        // One DB_HOST is enough to call a map an environment: STRIPE next to it is a secret too.
        $isEnvironment = preg_grep(self::ENV_VARIABLE, array_keys($data)) !== [];

        $out = [];
        foreach ($data as $key => $value) {
            if (in_array($key, $masked, true)) {
                $out[$key] = self::MASK;
            } elseif (is_int($key) || ! self::isSensitiveKey($key, $isEnvironment) || self::isPairName($key, $data)) {
                $out[$key] = self::clean($value, $key);
            }
        }

        return $out;
    }

    /**
     * `key` is dropped as a sensitive name, except in {key: DB_HOST, value: ...} where it is
     * the only entry that names its neighbour and looks like a name.
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function isPairName(string $key, array $data): bool
    {
        return array_values(preg_grep(self::NAME_SLOT, array_keys($data)) ?: []) === [$key]
            && preg_grep(self::VALUE_SLOT, array_keys($data)) !== []
            && is_string($data[$key]) && preg_match('/^[A-Za-z][\w.\-]{0,127}$/D', $data[$key]) === 1;
    }

    /**
     * In a list, a sensitive name announces the next element: [DB_PASSWORD, ...] or
     * [redis-server, --requirepass, ...].
     *
     * @param  list<mixed>  $data
     * @return list<mixed>
     */
    private static function stripList(array $data): array
    {
        $out = [];
        $previous = null;

        foreach ($data as $value) {
            $announced = is_string($previous) && preg_match('/^-{0,2}[\w\-]{1,64}$/', $previous) === 1
                && (self::isSuspiciousName($previous, self::ENV_VARIABLE) || in_array($previous, ['-u', '--user'], true));

            $out[] = $announced ? self::MASK : self::clean($value);
            $previous = $value;
        }

        return $out;
    }

    /**
     * The entries of a name/value pair whose value must go. Next to a suspicious name, all of
     * them. Otherwise every text but a number or an IP: the name of a variable does not always
     * tell that it holds a secret (stripe, database_url).
     *
     * @param  array<array-key, mixed>  $data
     * @return list<array-key>
     */
    private static function pairValues(array $data): array
    {
        $named = false;
        $suspicious = false;

        foreach ($data as $key => $value) {
            if (! is_string($value)) {
                continue;
            }
            if (self::matches(self::NAME_SLOT, (string) $key)) {
                $named = true;
                $suspicious = $suspicious || self::isSuspiciousName($value, self::ENV_VARIABLE);
            } elseif (self::matches(self::HINT_SLOT, (string) $key)) {
                $suspicious = $suspicious || self::isSuspiciousName($value);
            }
        }

        $masked = [];
        foreach ($data as $key => $value) {
            $harmless = $value === null || is_bool($value) || is_numeric($value)
                || (is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false)
                || (is_array($value) && ! $named);

            if (self::matches(self::VALUE_SLOT, (string) $key) && ($suspicious || ! $harmless)) {
                $masked[] = $key;
            } elseif ($suspicious && self::matches(self::LOOSE_VALUE_SLOT, (string) $key)) {
                $masked[] = $key;
            }
        }

        return $masked;
    }

    private static function clean(mixed $value, int|string $key = ''): mixed
    {
        if (is_object($value)) {
            // What the database would store, so that nothing hides in an object.
            $value = json_decode((string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION), true) ?? self::MASK;
        }

        return match (true) {
            is_array($value) => self::strip($value),
            is_string($value) => self::cleanText($value, (string) $key),
            is_scalar($value), $value === null => $value,
            default => self::MASK,
        };
    }

    private static function cleanText(string $text, string $key): string
    {
        $trimmed = trim($text);

        if ($trimmed === '' || strlen($text) > self::MAX_BYTES) {
            return $trimmed === '' ? $text : self::MASK;
        }

        if (in_array($trimmed[0], ['{', '[', '"'], true)) {
            $decoded = json_decode($trimmed, true);

            if (is_array($decoded) || is_string($decoded)) {
                $clean = self::clean($decoded, $key);

                return $clean === $decoded
                    ? $text
                    : (string) json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            }

            // Cut or malformed JSON: the pairs it holds cannot be told apart any more.
            if ($trimmed[0] !== '"' && str_contains($trimmed, '"') && self::matches('/'.self::WORDS.'/i', $trimmed)) {
                return self::MASK;
            }
        }

        // An env file, a compose file, a script, a PEM key: a value may run over several lines
        // and nothing the inventory needs does, so such a text is never kept.
        if (strpbrk($trimmed, "\r\n\v\f") !== false) {
            return self::MASK;
        }

        // A string that is one URL keeps its host and path. The user part ends at the last @:
        // a password that was not encoded may contain @ or /.
        if (self::matches('~^[a-z][\w+.\-:]*://\S+$~i', $text)) {
            $text = preg_replace([
                '~^([a-z][\w+.\-:]*://)\S*(?=@)~i',
                '~([?&#][\w.\-\[\]%]{0,64}(?:'.self::WORDS.'|sig)[\w.\-\[\]%]{0,64}=)[^&#]*~i',
            ], '$1'.self::MASK, $text) ?? self::MASK;
        }

        foreach (self::SECRET_TEXT as $pattern) {
            if (self::matches($pattern, $text)) {
                return self::MASK;
            }
        }

        return preg_match(self::IDENTIFIER, $key) !== 1 && self::isOpaque($text) ? self::MASK : $text;
    }

    /**
     * A long random string, whatever its name: 32 or more letters and digits in a row, or a
     * base64 text. A UUID, an image digest, a path or a long host name is not one.
     */
    private static function isOpaque(string $text): bool
    {
        $text = (string) preg_replace('/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|sha\d+:[0-9a-f]+/i', ' ', $text);

        if (self::matches('/(?<![A-Za-z0-9])(?=[A-Za-z]*\d)(?=\d*[A-Za-z])[A-Za-z0-9]{32,}/', $text)) {
            return true;
        }

        preg_match_all('/[A-Za-z0-9+\/_\-]{32,}/', $text, $runs);

        foreach ($runs[0] as $run) {
            // Words do not switch between lower case, upper case and digits this often.
            if (preg_match('/[a-z]/', $run) === 1 && preg_match('/[A-Z]/', $run) === 1
                && preg_match_all('/[a-z](?=[A-Z0-9])|[0-9](?=[A-Za-z])/', $run) >= 6) {
                return true;
            }
        }

        return false;
    }

    private static function isSensitiveKey(string $key, bool $isEnvironment): bool
    {
        if ($isEnvironment && self::matches(self::UPPERCASE_NAME, $key)) {
            return true;
        }

        return (self::isSuspiciousName($key) && ! self::matches(self::PRIVATE_ADDRESS, $key))
            // A key may itself hold a secret, a registry URL with its credentials for example.
            || self::cleanText($key, '') !== $key;
    }

    private static function isSuspiciousName(string $name, ?string $pattern = null): bool
    {
        return self::matches('/'.self::WORDS.'/i', $name) || ($pattern !== null && self::matches($pattern, $name));
    }

    /** An error of the regular expression engine counts as a match: what cannot be checked is masked. */
    private static function matches(string $pattern, string $subject): bool
    {
        return preg_match($pattern, $subject) !== 0;
    }

    /** @param  array<array-key, mixed>  $data */
    private static function size(array $data): int
    {
        return strlen((string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
