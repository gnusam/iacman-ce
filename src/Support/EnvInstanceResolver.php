<?php

namespace IacMan\Support;

use IacMan\Contracts\Integration;
use IacMan\Data\EnvField;
use IacMan\Data\InstanceConfig;
use Illuminate\Support\Env;

/**
 * Turns the process environment into InstanceConfig objects:
 *
 * - `<PREFIX>_INSTANCES=default,foo` lists the instances; unset or empty means `default`;
 * - `<PREFIX>_<FIELD>` belongs to `default`, `<PREFIX>_<NAME>_<FIELD>` to a named instance;
 * - `<VARIABLE>_FILE` holds the absolute path of a file (a Docker secret) to read instead.
 *
 * The environment is read on every call and never through config(): `config:cache` neither
 * changes the result nor stores a secret. Errors name variables and never quote a value,
 * because a secret may sit in the wrong one (a token in `_FILE`, a JSON in `_INSTANCES`).
 */
final class EnvInstanceResolver
{
    private const PREFIX = '/\A[A-Z][A-Z0-9_]*\z/';

    /**
     * Env::get() reads $_SERVER first, and in a web request PHP fills it from the request:
     * HTTP_* from the headers, PHP_AUTH_USER, PHP_AUTH_PW and REMOTE_USER from basic auth,
     * CONTENT_TYPE, QUERY_STRING, PATH_INFO, REQUEST_URI, SERVER_NAME, and SSL_* or REDIRECT_*
     * under some servers. A prefix whose first segment starts one of these families would
     * let a visitor set a value: one variable of each family is enough to refuse it.
     */
    private const REQUEST_VARIABLES = [
        'HTTP_HOST', 'HTTPS', 'REMOTE_ADDR', 'SERVER_NAME', 'REQUEST_URI', 'CONTENT_TYPE', 'QUERY_STRING',
        'PATH_INFO', 'SCRIPT_NAME', 'DOCUMENT_URI', 'AUTH_TYPE', 'PHP_AUTH_PW', 'GATEWAY_INTERFACE',
        'SSL_PROTOCOL', 'REDIRECT_STATUS', 'ORIG_PATH_INFO', 'CONTEXT_PREFIX', 'UNIQUE_ID', 'FCGI_ROLE',
    ];

    private const INSTANCE_NAME = '/\A[a-z0-9][a-z0-9-]*\z/';

    /**
     * The configured instances, ready to use.
     *
     * @return list<InstanceConfig>
     */
    public function resolve(Integration $integration): array
    {
        return array_values(array_filter(array_column($this->inspect($integration)['instances'], 'config')));
    }

    /**
     * Every instance with its state, for diagnostics. `missing` names the required variables
     * without a usable value. `absent` means that nothing at all was set for the implicit
     * default instance: the integration is simply not used. A user mistake is reported in
     * `errors`, never thrown, so that the application still starts and can display it.
     *
     * @return array{
     *     instances: list<array{name: string, status: 'configured'|'incomplete'|'absent', config: ?InstanceConfig, missing: list<string>}>,
     *     errors: list<string>
     * }
     */
    public function inspect(Integration $integration): array
    {
        $prefix = $integration->envPrefix();
        $requestFamilies = array_map(fn (string $variable) => strtok($variable, '_'), self::REQUEST_VARIABLES);

        if (preg_match(self::PREFIX, $prefix) !== 1 || in_array(strtok($prefix, '_'), $requestFamilies, true)) {
            throw new \LogicException("Integration {$integration->key()}: the environment prefix must be made of A-Z, 0-9 and _, and its first segment must not be that of a variable PHP fills from the request (HTTP_HOST, REMOTE_ADDR, SERVER_NAME, CONTENT_TYPE, PHP_AUTH_PW...).");
        }

        $fields = $integration->envFields();
        $secretFields = array_values(array_map(
            fn (EnvField $field) => $field->name,
            array_filter($fields, fn (EnvField $field) => $field->secret),
        ));

        $errors = [];
        $instances = [];

        foreach ($this->instanceNames($integration, $errors) as $name) {
            $values = [];
            $missing = [];
            $problems = [];
            $touched = $this->env($this->listVariable($integration)) !== null;

            foreach ($fields as $field) {
                $variable = $this->variable($integration, $name, $field);
                $touched = $touched || $this->env($variable) !== null || $this->env("{$variable}_FILE") !== null;
                $values[$field->name] = $this->read($variable, $problems) ?? $field->default;

                if ($field->required && ($values[$field->name] ?? '') === '') {
                    $missing[] = $variable;
                }
            }

            $configured = $missing === [] && $problems === [];
            $instances[] = [
                'name' => $name,
                'status' => $configured ? 'configured' : ($touched ? 'incomplete' : 'absent'),
                'config' => $configured ? new InstanceConfig($integration->key(), $name, $values, $secretFields) : null,
                'missing' => $missing,
            ];
            $errors = [...$errors, ...$problems];
        }

        return ['instances' => $instances, 'errors' => $errors];
    }

    /**
     * One mistake rejects the whole list: what is left of a broken value (a JSON split on
     * its commas) must not become an instance name, which is displayed and stored.
     *
     * @param  list<string>  $errors
     * @return list<string>
     */
    private function instanceNames(Integration $integration, array &$errors): array
    {
        $list = $this->listVariable($integration);
        $names = array_map(trim(...), explode(',', $this->env($list) ?? 'default'));

        foreach ($names as $name) {
            if (preg_match(self::INSTANCE_NAME, $name) !== 1) {
                $errors[] = "{$list} must be a comma-separated list of names made of a-z, 0-9 and hyphens, for example: default,second.";

                return [];
            }
        }

        if (! $integration->multiInstance() && $names !== ['default']) {
            $errors[] = "{$list} must be removed: this integration supports a single instance.";

            return [];
        }

        // Fields HOST and DB_HOST make <PREFIX>_DB_HOST ambiguous once an instance is named
        // `db`: one account would silently receive the settings of the other.
        $owners = [];
        foreach ($names as $name) {
            foreach ($integration->envFields() as $field) {
                foreach (['', '_FILE'] as $suffix) {
                    $variable = $this->variable($integration, $name, $field).$suffix;

                    if (isset($owners[$variable])) {
                        $errors[] = "{$list}: instances {$owners[$variable]} and {$name} would both read {$variable}, rename or remove one of them.";

                        return [];
                    }
                    $owners[$variable] = $name;
                }
            }
        }

        return $names;
    }

    private function listVariable(Integration $integration): string
    {
        return "{$integration->envPrefix()}_INSTANCES";
    }

    private function variable(Integration $integration, string $instance, EnvField $field): string
    {
        $segment = $instance === 'default' ? '' : strtoupper(str_replace('-', '_', $instance)).'_';

        return "{$integration->envPrefix()}_{$segment}{$field->name}";
    }

    /**
     * The value of a variable, or the trimmed content of the file its `_FILE` variant points
     * to. The path must be absolute: the working directory differs between web and artisan.
     *
     * @param  list<string>  $problems
     */
    private function read(string $variable, array &$problems): ?string
    {
        $value = $this->env($variable);
        $path = $this->env("{$variable}_FILE");

        if ($path === null) {
            return $value;
        }

        if ($value !== null) {
            $problems[] = "Set either {$variable} or {$variable}_FILE, not both.";

            return null;
        }

        // Silenced: a PHP warning would quote the path, and Laravel would throw and log it.
        $content = str_starts_with($path, '/') && @is_file($path) ? @file_get_contents($path) : false;

        if ($content === false) {
            $problems[] = "{$variable}_FILE must be the absolute path of a readable file.";

            return null;
        }

        $content = trim($content);

        return $content === '' ? null : $content;
    }

    /** Null when unset or blank. Env::get() turns the words true and false into booleans. */
    private function env(string $variable): ?string
    {
        $value = Env::get($variable);
        $value = is_bool($value) ? var_export($value, true) : (string) $value;

        return trim($value) === '' ? null : $value;
    }
}
