<?php

namespace App\Integrations\Dokploy;

use IacMan\Contracts\Collector;
use IacMan\Data\DiscoveredResource;
use IacMan\Data\InstanceConfig;
use IacMan\Support\PickFields;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Dokploy: what runs on one Dokploy host, read-only. `GET /api/project.all` lists the projects with
 * their environments and, in each, the applications and composes; every one of them is then read
 * with `application.one` or `compose.one`. One `hosted_app` resource per application or compose,
 * without a cost of its own.
 *
 * Those detail answers carry the secrets of the deployment (environment, build arguments, the
 * compose file, registry and database passwords, webhook tokens, SSH keys), so `raw` and `specs`
 * are built from a whitelist and the only thing taken from the compose file is derived
 * (the public hosts and the image names). The pass fails on any answer that is not what the
 * API documents: the caller concludes that an application is gone from a list that does not have
 * it, so a partial list is worse than none.
 */
final class DokployCollector implements Collector
{
    private const TIMEOUT_SECONDS = 30;

    /** Fields that `raw` keeps from an application or a compose: inventory data only. */
    private const RAW_DETAIL = [
        'composeId', 'applicationId', 'appName', 'name', 'sourceType', 'composeType',
        'composeStatus', 'applicationStatus', 'autoDeploy', 'createdAt',
        'gitlabBranch', 'githubBranch', 'customGitBranch', 'branch',
        'domains.*.host', 'domains.*.path', 'domains.*.https', 'domains.*.port',
        'deployments.*.status', 'deployments.*.createdAt',
    ];

    public function __construct(private readonly InstanceConfig $instance) {}

    public function discover(): array
    {
        $base = $this->base();
        $server = $this->instance->get('SERVER');
        $resources = [];

        foreach ($this->list($base, '/project.all') as $project) {
            if (! is_array($project) || ! is_array($project['environments'] ?? null) || ! array_is_list($project['environments'])) {
                throw new \RuntimeException('Dokploy: a project of project.all has no "environments" list.');
            }

            foreach ($project['environments'] as $environment) {
                if (! is_array($environment)) {
                    throw new \RuntimeException('Dokploy: an environment of project.all is not an object.');
                }

                // Kind of resource => [its list in an environment, its id field].
                foreach (['compose' => ['compose', 'composeId'], 'application' => ['applications', 'applicationId']] as $kind => [$listField, $idField]) {
                    $summaries = $environment[$listField] ?? null;

                    if (! is_array($summaries) || ! array_is_list($summaries)) {
                        throw new \RuntimeException("Dokploy: an environment of project.all has no \"{$listField}\" list.");
                    }

                    foreach ($summaries as $summary) {
                        $id = is_array($summary) ? ($summary[$idField] ?? null) : null;

                        if (! is_string($id) || $id === '') {
                            throw new \RuntimeException("Dokploy: an item of project.all has no {$idField}.");
                        }

                        $detail = $this->object($base, "/{$kind}.one", [$idField => $id]);

                        if (($detail[$idField] ?? null) !== $id) {
                            throw new \RuntimeException("Dokploy: {$kind}.one answered for another {$idField}.");
                        }

                        $resources[] = $this->hostedApp($kind, $id, $project, $environment, $detail, $server);
                    }
                }
            }
        }

        return $resources;
    }

    /**
     * @param  array<string, mixed>  $project
     * @param  array<string, mixed>  $environment
     * @param  array<string, mixed>  $detail
     */
    private function hostedApp(string $kind, string $id, array $project, array $environment, array $detail, ?string $server): DiscoveredResource
    {
        $composeFile = is_string($detail['composeFile'] ?? null) ? $detail['composeFile'] : '';
        $deployments = array_filter(is_array($detail['deployments'] ?? null) ? $detail['deployments'] : [], 'is_array');
        usort($deployments, fn (array $a, array $b) => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
        $last = $deployments[0] ?? [];

        // A compose written by hand routes in its Traefik labels, not in the domains table.
        $hosts = collect(is_array($detail['domains'] ?? null) ? $detail['domains'] : [])
            ->map(fn ($domain) => is_array($domain) ? ($domain['host'] ?? null) : null)
            ->concat(self::hostsFromComposeFile($composeFile))
            ->filter(fn ($host) => is_string($host) && trim($host) !== '')
            ->map(fn (string $host) => Str::lower(trim($host)))
            ->unique()
            ->values()
            ->all();

        return DiscoveredResource::fromArray([
            'external_id' => "{$kind}:{$id}",
            'type' => 'hosted_app',
            'name' => self::text($detail['name'] ?? null) ?? self::text($project['name'] ?? null) ?? $id,
            'status' => self::text($detail['composeStatus'] ?? $detail['applicationStatus'] ?? null),
            'specs' => [
                'kind' => $kind,
                'project' => self::text($project['name'] ?? null),
                // Not named "environment": RawRedactor drops every key that has "env" in it.
                'stage' => self::text($environment['name'] ?? null),
                'app_name' => self::text($detail['appName'] ?? null),
                'source_type' => self::text($detail['sourceType'] ?? null),
                'repository' => self::repositoryOf($detail),
                'branch' => self::text($detail['gitlabBranch'] ?? $detail['githubBranch'] ?? $detail['customGitBranch'] ?? $detail['branch'] ?? null),
                'auto_deploy' => (bool) ($detail['autoDeploy'] ?? false),
                'hosts' => $hosts,
                'services' => self::servicesFromComposeFile($composeFile),
                'last_deployed_at' => self::text($last['createdAt'] ?? null),
                'last_deployment_status' => self::text($last['status'] ?? null),
                'created_at' => self::text($detail['createdAt'] ?? null),
                'dokploy_project_id' => self::text($project['projectId'] ?? null),
            ],
            'raw' => PickFields::from($detail, self::RAW_DETAIL),
            'hosted_on_server' => $server,
        ]);
    }

    /**
     * The Traefik rules `Host(`a.example.com`)`, alone or joined by `||`.
     *
     * @return list<string>
     */
    public static function hostsFromComposeFile(string $composeFile): array
    {
        if ($composeFile === '') {
            return [];
        }

        preg_match_all('/Host\(\s*[`\'"]([^`\'"]+)[`\'"]\s*\)/i', $composeFile, $matches);

        return array_values(array_unique(array_map('strtolower', $matches[1])));
    }

    /**
     * The images of the services, to read "WordPress + MariaDB" at a glance. A registry login
     * written in front of the host (`user:secret@registry/image`) is cut off.
     *
     * @return list<string>
     */
    public static function servicesFromComposeFile(string $composeFile): array
    {
        if ($composeFile === '') {
            return [];
        }

        preg_match_all('/^\s*image:\s*["\']?([^\s"\']+)/m', $composeFile, $matches);

        return array_values(array_unique(array_map(
            fn (string $image) => preg_replace('~^[^/@]+@(?=[^@]*/)~', '', $image),
            $matches[1],
        )));
    }

    /**
     * The repository of an application or compose, without the login a Git URL may carry.
     *
     * @param  array<string, mixed>  $detail
     */
    private static function repositoryOf(array $detail): ?string
    {
        foreach (['gitlabRepository', 'githubRepository', 'customGitUrl', 'repository'] as $key) {
            $value = self::text($detail[$key] ?? null);

            if ($value === null) {
                continue;
            }

            $owner = self::text($detail['gitlabPathNamespace'] ?? $detail['gitlabOwner'] ?? $detail['githubOwner'] ?? null);
            $repository = $owner !== null && ! str_contains($value, '/') ? "{$owner}/{$value}" : $value;

            return self::withoutCredentials($repository);
        }

        return null;
    }

    /**
     * Cuts the login in front of the host of a URL, and its query and fragment: all three can hold a
     * token. An SSH address of the `git@...:path` kind has no secret in it and is kept as it is.
     */
    private static function withoutCredentials(string $url): string
    {
        $url = preg_replace('~^([a-z][a-z0-9+.\-]*://)[^/]*@~i', '$1', $url);

        return preg_replace('~[?#].*$~', '', $url);
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /**
     * The base of the API: DOKPLOY_URL with or without its `/api`, which is the documented path.
     * The value may hold a login, so it is never quoted in an error.
     */
    private function base(): string
    {
        $url = rtrim($this->instance->require('URL'), '/');
        $parts = parse_url($url);

        if ($parts === false || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            throw new \RuntimeException('Dokploy: the URL of the instance is not an http(s) address.');
        }

        return str_ends_with($url, '/api') ? $url : $url.'/api';
    }

    /**
     * @return list<mixed>
     */
    private function list(string $base, string $path): array
    {
        $answer = $this->get($base, $path);

        if (! array_is_list($answer)) {
            throw new \RuntimeException("Dokploy: {$path} did not answer with a list.");
        }

        return $answer;
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function object(string $base, string $path, array $query): array
    {
        $answer = $this->get($base, $path, $query);

        if ($answer === [] || array_is_list($answer)) {
            throw new \RuntimeException("Dokploy: {$path} did not answer with an object.");
        }

        return $answer;
    }

    /**
     * @param  array<string, string>  $query
     * @return array<array-key, mixed>
     */
    private function get(string $base, string $path, array $query = []): array
    {
        // No redirect: the key must not follow one to another host, and a moved API is an error to read.
        $response = Http::withHeaders(['x-api-key' => $this->instance->require('API_KEY')])
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->withoutRedirecting()
            ->get($base.$path, $query)
            ->throw();

        $json = $response->json();

        if (! is_array($json)) {
            throw new \RuntimeException("Dokploy: {$path} answered HTTP {$response->status()} without a JSON body.");
        }

        return $json;
    }
}
