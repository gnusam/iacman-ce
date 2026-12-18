<?php

namespace Tests\Feature\Integrations;

use App\Integrations\HetznerCloud\HetznerCloudIntegration;
use App\Models\Provider;
use App\Models\Resource;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use IacMan\Contracts\Integration;
use IacMan\Data\DiscoveredResource;
use IacMan\Data\InstanceConfig;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HetznerCloudCollectorTest extends TestCase
{
    use RefreshDatabase;

    /** The API token of the instance, and a secret the API would return: neither may reach the database. */
    private const TOKEN = 'canary-token-value';

    private const CANARY = 'canary-secret-value';

    /** The token of a second project: one token only opens one project. */
    private const SECOND_TOKEN = 'canary-second-token';

    protected function setUp(): void
    {
        parent::setUp();

        $this->useShippedIntegrations();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HCLOUD_TOKEN'], $_SERVER['HCLOUD_INSTANCES'], $_SERVER['HCLOUD_SECOND_TOKEN']);

        parent::tearDown();
    }

    public function test_without_its_variable_the_integration_is_inactive_and_with_it_active(): void
    {
        $this->assertContains('hetzner_cloud', $this->keys($this->registry()->installed()));
        $this->assertNotContains('hetzner_cloud', $this->keys($this->registry()->active()));

        $this->assertSame(0, $this->collect());
        $this->assertSame(0, Provider::count());

        $_SERVER['HCLOUD_TOKEN'] = self::TOKEN;

        $this->assertContains('hetzner_cloud', $this->keys($this->registry()->active()));
    }

    public function test_the_provider_keeps_the_key_and_the_kind_of_the_first_collector(): void
    {
        $_SERVER['HCLOUD_TOKEN'] = self::TOKEN;
        $this->fakeApi();

        $this->collect();

        $provider = Provider::firstOrFail();
        $this->assertSame('hetzner-cloud', $provider->key);
        $this->assertSame('hetzner_cloud', $provider->kind);
        $this->assertTrue($provider->billable);
    }

    public function test_a_server_comes_with_the_net_price_of_its_location(): void
    {
        $this->fakeApi();

        $server = $this->resource('42');

        $this->assertSame('cloud_server', $server->type);
        $this->assertSame('web-1', $server->name);
        $this->assertSame('running', $server->status);
        $this->assertSame('loc-1', $server->region);
        $this->assertSame('192.0.2.10', $server->ipv4);
        $this->assertSame('2001:db8::/64', $server->ipv6);
        $this->assertSame(['server_type' => 'cx-small', 'cores' => 2, 'ram_gb' => 4, 'disk_gb' => 40], $server->specs);
        $this->assertSame(4.15, $server->monthlyCost);
        $this->assertSame('EUR', $server->currency);
        $this->assertSame('hetzner_api', $server->costSource);
    }

    public function test_a_server_without_a_price_for_its_location_takes_the_first_one_and_without_any_has_none(): void
    {
        $other = $this->server(['id' => 43, 'name' => 'web-2', 'datacenter' => ['name' => 'dc-9', 'location' => ['name' => 'loc-9']]]);
        $free = $this->server(['id' => 44, 'name' => 'web-3']);
        $free['server_type']['prices'] = [];
        $this->fakeApi(['/v1/servers' => [$this->listing('servers', [$this->server(), $other, $free])]]);

        $this->assertSame(9.0, $this->resource('43')->monthlyCost);
        $this->assertNull($this->resource('44')->monthlyCost);
    }

    public function test_a_volume_costs_its_size_times_the_price_per_gb(): void
    {
        $this->fakeApi();

        $volume = $this->resource('7');

        $this->assertSame('volume', $volume->type);
        $this->assertSame('data-1', $volume->name);
        $this->assertSame('available', $volume->status);
        $this->assertSame('loc-1', $volume->region);
        $this->assertSame(['size_gb' => 50.0, 'format' => 'ext4', 'server' => 42], $volume->specs);
        $this->assertSame(2.2, $volume->monthlyCost);
        $this->assertSame('hetzner_api', $volume->costSource);
    }

    public function test_a_load_balancer_comes_with_its_type_price(): void
    {
        $this->fakeApi();

        $balancer = $this->resource('9');

        $this->assertSame('load_balancer', $balancer->type);
        $this->assertNull($balancer->status);
        $this->assertSame('loc-1', $balancer->region);
        $this->assertSame('192.0.2.20', $balancer->ipv4);
        $this->assertSame('2001:db8:1::1', $balancer->ipv6);
        $this->assertSame(['lb_type' => 'lb11'], $balancer->specs);
        $this->assertSame(5.39, $balancer->monthlyCost);
    }

    public function test_a_floating_ip_is_named_after_its_address_and_priced_from_the_pricing(): void
    {
        $this->fakeApi();

        $ip = $this->resource('5');

        $this->assertSame('floating_ip', $ip->type);
        $this->assertSame('192.0.2.30', $ip->name);
        $this->assertSame('active', $ip->status);
        $this->assertSame('loc-1', $ip->region);
        $this->assertSame('192.0.2.30', $ip->ipv4);
        $this->assertNull($ip->ipv6);
        $this->assertSame(['ip' => '192.0.2.30', 'ip_type' => 'ipv4', 'server' => 42], $ip->specs);
        $this->assertSame(3.0, $ip->monthlyCost);
    }

    public function test_a_floating_ip_is_priced_by_its_type_and_its_home_location_when_the_pricing_lists_them(): void
    {
        $price = fn (string $net) => ['price_monthly' => ['net' => $net, 'gross' => '9.9900']];
        $this->fakeApi([
            '/v1/pricing' => [['pricing' => [
                'currency' => 'EUR',
                'floating_ips' => [
                    ['type' => 'ipv4', 'prices' => [['location' => 'loc-1', ...$price('4.0000')], ['location' => 'loc-2', ...$price('4.5000')]]],
                    ['type' => 'ipv6', 'prices' => [['location' => 'loc-1', ...$price('1.2000')]]],
                ],
                // Deprecated by the API: only read when `floating_ips` is absent.
                'floating_ip' => $price('3.0000'),
            ]]],
            '/v1/floating_ips' => [$this->listing('floating_ips', [
                ['id' => 5, 'name' => '', 'ip' => '192.0.2.30', 'type' => 'ipv4', 'blocked' => false, 'server' => 42, 'home_location' => ['name' => 'loc-2']],
                ['id' => 6, 'name' => 'v6', 'ip' => '2001:db8:9::', 'type' => 'ipv6', 'blocked' => false, 'server' => 42, 'home_location' => ['name' => 'loc-1']],
            ])],
        ]);

        $found = [];
        foreach ($this->discover() as $resource) {
            $found[$resource->externalId] = $resource;
        }

        $this->assertSame(4.5, $found['5']->monthlyCost);
        $this->assertSame(1.2, $found['6']->monthlyCost);
        $this->assertSame('EUR', $found['5']->currency);
    }

    public function test_a_primary_ip_reads_its_location_and_still_the_datacenter_of_the_former_answers(): void
    {
        $this->fakeApi([
            '/v1/primary_ips' => [$this->listing('primary_ips', [
                ['id' => 71, 'name' => 'now', 'ip' => '192.0.2.41', 'type' => 'ipv4', 'blocked' => false, 'assignee_id' => 42, 'location' => ['name' => 'loc-2', 'city' => 'Elsewhere']],
                ['id' => 72, 'name' => 'then', 'ip' => '192.0.2.42', 'type' => 'ipv4', 'blocked' => false, 'assignee_id' => 42, 'datacenter' => ['name' => 'dc-1', 'location' => ['name' => 'loc-1']]],
            ])],
        ]);

        $this->assertSame('loc-2', $this->resource('71')->region);
        $this->assertSame(['name' => 'loc-2'], $this->resource('71')->raw['location']);
        $this->assertSame('loc-1', $this->resource('72')->region);
    }

    public function test_primary_ips_are_listed_without_a_price(): void
    {
        $this->fakeApi();

        $v4 = $this->resource('3');
        $this->assertSame('primary_ip', $v4->type);
        $this->assertSame('primary-1', $v4->name);
        $this->assertSame('blocked', $v4->status);
        $this->assertSame('loc-1', $v4->region);
        $this->assertSame('192.0.2.40', $v4->ipv4);
        $this->assertSame(['ip' => '192.0.2.40', 'ip_type' => 'ipv4', 'assignee_id' => 42], $v4->specs);
        $this->assertNull($v4->monthlyCost);
        $this->assertSame('hetzner_api', $v4->costSource);

        $v6 = $this->resource('4');
        $this->assertNull($v6->ipv4);
        $this->assertSame('2001:db8:2::/64', $v6->ipv6);
        $this->assertSame('active', $v6->status);
    }

    public function test_every_list_is_read_to_its_last_page_with_the_token_in_a_header_only(): void
    {
        $second = $this->server(['id' => 45, 'name' => 'web-4']);
        $this->fakeApi(['/v1/servers' => [
            ['servers' => [$this->server()], 'meta' => ['pagination' => ['page' => 1, 'next_page' => 2, 'total_entries' => 2]]],
            ['servers' => [$second], 'meta' => ['pagination' => ['page' => 2, 'next_page' => null, 'total_entries' => 2]]],
        ]]);

        $found = $this->discover();

        $this->assertSame(['42', '45'], array_values(array_map(fn (DiscoveredResource $r) => $r->externalId, array_filter($found, fn (DiscoveredResource $r) => $r->type === 'cloud_server'))));

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.hetzner.cloud/v1/servers?page=2&per_page=50');
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.self::TOKEN));
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('api.hetzner.cloud', parse_url($request->url(), PHP_URL_HOST));
            $this->assertStringNotContainsString(self::TOKEN, $request->url());
        }
    }

    /** A raw answer, for the data providers: the Http facade does not exist yet when they run. */
    private static function answer(int $code, string $body): GuzzleResponse
    {
        return new GuzzleResponse($code, ['Content-Type' => 'application/json'], $body);
    }

    /** @return array<string, array{array<string, mixed>, class-string<\Throwable>}> */
    public static function failures(): array
    {
        $page = fn (string $key, array $items, ?int $next = null, ?int $total = null) => [
            $key => $items, 'meta' => ['pagination' => ['next_page' => $next, 'total_entries' => $total ?? count($items)]],
        ];

        return [
            'server error on the pricing' => [['/v1/pricing' => [self::answer(500, 'boom')]], RequestException::class],
            'bad token' => [['/v1/servers' => [self::answer(401, '{"error":{"code":"unauthorized"}}')]], RequestException::class],
            'rate limited' => [['/v1/volumes' => [self::answer(429, '{"error":{"code":"rate_limit_exceeded"}}')]], RequestException::class],
            'error on the second page' => [['/v1/servers' => [$page('servers', [['id' => 1, 'name' => 'a']], 2, 2), self::answer(502, 'boom')]], RequestException::class],
            'answer that is not JSON' => [['/v1/floating_ips' => [self::answer(200, '<html>maintenance</html>')]], \RuntimeException::class],
            'pricing without its object' => [['/v1/pricing' => [['currency' => 'EUR']]], \RuntimeException::class],
            'list missing from the answer' => [['/v1/volumes' => [['meta' => ['pagination' => ['next_page' => null]]]]], \RuntimeException::class],
            'pagination missing' => [['/v1/servers' => [['servers' => []]]], \RuntimeException::class],
            'item without an id' => [['/v1/servers' => [$page('servers', [['name' => 'no-id']])]], \RuntimeException::class],
            'next page that goes back' => [['/v1/servers' => [$page('servers', [['id' => 1, 'name' => 'a']], 1, 1)]], \RuntimeException::class],
            'last page announced too early' => [['/v1/servers' => [$page('servers', [['id' => 1, 'name' => 'a']], null, 3)]], \RuntimeException::class],
        ];
    }

    /**
     * @param  array<string, list<mixed>>  $routes
     * @param  class-string<\Throwable>  $exception
     */
    #[DataProvider('failures')]
    public function test_an_error_a_malformed_answer_or_an_incomplete_pagination_throws_instead_of_returning_a_partial_list(array $routes, string $exception): void
    {
        $this->fakeApi($routes);

        $this->expectException($exception);

        $this->discover();
    }

    public function test_a_failed_pass_stores_nothing_and_does_not_quote_the_token(): void
    {
        $_SERVER['HCLOUD_TOKEN'] = self::TOKEN;
        $this->fakeApi(['/v1/primary_ips' => [self::answer(503, '{"error":{"message":"unavailable"}}')]]);

        $status = $this->collect();

        $this->assertSame(1, $status);
        $this->assertStringContainsString('collection failed, nothing was stored', Artisan::output());
        $this->assertStringNotContainsString(self::TOKEN, Artisan::output());
        $this->assertSame(0, Resource::count());
        $this->assertNull(Provider::firstOrFail()->last_collected_at);
    }

    public function test_no_secret_of_the_answer_reaches_the_database(): void
    {
        $_SERVER['HCLOUD_TOKEN'] = self::TOKEN;
        $this->fakeApi();

        $status = $this->collect();

        $this->assertSame(0, $status);
        $this->assertSame(6, Resource::count());

        $stored = json_encode([DB::table('resources')->get(), DB::table('providers')->get(), DB::table('servers')->get()]);
        $this->assertStringNotContainsString(self::CANARY, $stored);
        $this->assertStringNotContainsString(self::TOKEN, $stored);
        $this->assertStringNotContainsString(self::CANARY, Artisan::output());

        // The whitelist keeps the inventory data...
        $raw = Resource::where('external_id', '42')->firstOrFail()->raw;
        $this->assertSame(42, $raw['id']);
        $this->assertSame('cx-small', $raw['server_type']['name']);
        $this->assertSame('debian-12', $raw['image']['name']);
        $this->assertEquals([['network' => 11, 'ip' => '10.0.0.2']], $raw['private_net'], 'a nested field that was not named is left out too');
        $this->assertSame('blue', $raw['labels']['team']);

        // ... and leaves out what was never asked for, whatever its name.
        foreach (['root_password', 'user_data', 'env', 'api_token', 'ssh_keys', 'mac_address'] as $field) {
            $this->assertArrayNotHasKey($field, $raw);
        }
        $this->assertArrayNotHasKey('prices', $raw['server_type']);
        $this->assertArrayNotHasKey('linux_device', Resource::where('external_id', '7')->firstOrFail()->raw);
        $this->assertArrayNotHasKey('services', Resource::where('external_id', '9')->firstOrFail()->raw);

        // A whitelisted field that carries a secret goes through the redactor, the second filter.
        $this->assertArrayNotHasKey('db_password', $raw['labels']);
        $this->assertStringNotContainsString(self::CANARY, json_encode($raw['labels']));
    }

    public function test_two_projects_are_two_providers_and_the_same_id_in_both_does_not_collide(): void
    {
        $this->configureTwoProjects();
        $this->fakeTwoProjects(secondStatus: 200);

        $this->assertSame(0, $this->collect());

        $first = Provider::where('key', 'hetzner-cloud')->firstOrFail();
        $second = Provider::where('key', 'hetzner-cloud-second')->firstOrFail();
        $this->assertSame(['hetzner_cloud', 'hetzner_cloud'], [$first->kind, $second->kind]);
        $this->assertSame(2, Provider::count());

        // Both projects have a server 42: one row each, told apart by the provider.
        $this->assertSame(6, $first->resources()->count());
        $this->assertSame(1, $second->resources()->count());
        $this->assertSame('web-1', $first->resources()->where('external_id', '42')->firstOrFail()->name);
        $this->assertSame('web-b', $second->resources()->where('external_id', '42')->firstOrFail()->name);

        // Each instance asked with its own token, and none went to the other project.
        foreach (Http::recorded() as [$request]) {
            $this->assertContains($request->header('Authorization')[0], ['Bearer '.self::TOKEN, 'Bearer '.self::SECOND_TOKEN]);
        }
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.self::SECOND_TOKEN) && str_ends_with($request->url(), '/v1/pricing'));

        $stored = json_encode([DB::table('resources')->get(), DB::table('providers')->get()]);
        $this->assertStringNotContainsString(self::SECOND_TOKEN, $stored);
    }

    public function test_a_project_that_fails_does_not_stop_the_other_one(): void
    {
        $this->configureTwoProjects();
        $this->fakeTwoProjects(secondStatus: 401);

        $this->assertSame(1, $this->collect());

        $this->assertNotNull(Provider::where('key', 'hetzner-cloud')->firstOrFail()->last_collected_at);
        $this->assertNull(Provider::where('key', 'hetzner-cloud-second')->firstOrFail()->last_collected_at);
        $this->assertSame(0, Resource::where('provider_id', Provider::where('key', 'hetzner-cloud-second')->value('id'))->count());
        $this->assertStringNotContainsString(self::SECOND_TOKEN, Artisan::output());
    }

    private function configureTwoProjects(): void
    {
        $_SERVER['HCLOUD_INSTANCES'] = 'default,second';
        $_SERVER['HCLOUD_TOKEN'] = self::TOKEN;
        $_SERVER['HCLOUD_SECOND_TOKEN'] = self::SECOND_TOKEN;
    }

    /** The default project answers as in fakeApi(); the second one has a single server, also numbered 42. */
    private function fakeTwoProjects(int $secondStatus): void
    {
        $this->fakeApi(project: function (Request $request) use ($secondStatus) {
            if (! $request->hasHeader('Authorization', 'Bearer '.self::SECOND_TOKEN)) {
                return null;
            }
            if ($secondStatus !== 200) {
                return Http::response(['error' => ['code' => 'unauthorized']], $secondStatus);
            }

            $path = parse_url($request->url(), PHP_URL_PATH);

            return Http::response(match ($path) {
                '/v1/pricing' => ['pricing' => ['currency' => 'EUR', 'floating_ip' => ['price_monthly' => ['net' => '3.0000']], 'volume' => ['price_per_gb_month' => ['net' => '0.0440']]]],
                '/v1/servers' => $this->listing('servers', [$this->server(['name' => 'web-b'])]),
                '/v1/volumes' => $this->listing('volumes', []),
                '/v1/load_balancers' => $this->listing('load_balancers', []),
                '/v1/floating_ips' => $this->listing('floating_ips', []),
                '/v1/primary_ips' => $this->listing('primary_ips', []),
                default => throw new \LogicException("Unexpected request to {$request->url()}"),
            });
        });
    }

    private function resource(string $externalId): DiscoveredResource
    {
        foreach ($this->discover() as $resource) {
            if ($resource->externalId === $externalId) {
                return $resource;
            }
        }

        $this->fail("No resource {$externalId}.");
    }

    /** @return list<DiscoveredResource> */
    private function discover(): array
    {
        $instance = new InstanceConfig('hetzner_cloud', 'default', ['TOKEN' => self::TOKEN], ['TOKEN']);

        return (new HetznerCloudIntegration)->collector($instance)->discover();
    }

    private function collect(): int
    {
        $this->registry();

        return Artisan::call('iacman:collect');
    }

    private function registry(): IntegrationRegistry
    {
        $this->app->forgetInstance(IntegrationRegistry::class);

        return $this->app->make(IntegrationRegistry::class);
    }

    /**
     * @param  list<Integration>  $integrations
     * @return list<string>
     */
    private function keys(array $integrations): array
    {
        return array_map(fn ($integration) => $integration->key(), $integrations);
    }

    /**
     * Serves the API from memory. A route is a path and the list of its pages (an array is a
     * 200 answer, a response is returned as it is); the ones not given are empty, and the pages
     * are told apart by the `page` query parameter.
     *
     * @param  array<string, list<mixed>>  $routes
     * @param  (\Closure(Request): mixed)|null  $project  answers first for another project (its own token); null passes to the routes
     */
    private function fakeApi(array $routes = [], ?\Closure $project = null): void
    {
        $routes = [
            '/v1/pricing' => [['pricing' => [
                'currency' => 'EUR',
                'floating_ip' => ['price_monthly' => ['net' => '3.0000', 'gross' => '3.5700']],
                'volume' => ['price_per_gb_month' => ['net' => '0.0440', 'gross' => '0.0524']],
            ]]],
            '/v1/servers' => [$this->listing('servers', [$this->server()])],
            '/v1/volumes' => [$this->listing('volumes', [$this->volume()])],
            '/v1/load_balancers' => [$this->listing('load_balancers', [$this->loadBalancer()])],
            '/v1/floating_ips' => [$this->listing('floating_ips', [$this->floatingIp()])],
            '/v1/primary_ips' => [$this->listing('primary_ips', $this->primaryIps())],
            ...$routes,
        ];

        Http::fake(function (Request $request) use ($routes, $project) {
            if ($project !== null && ($other = $project($request)) !== null) {
                return $other;
            }

            $url = parse_url($request->url());
            parse_str($url['query'] ?? '', $query);

            $pages = $routes[$url['path']] ?? throw new \LogicException("Unexpected request to {$request->url()}");
            $answer = $pages[((int) ($query['page'] ?? 1)) - 1] ?? throw new \LogicException("No page for {$request->url()}");

            return is_array($answer) ? Http::response($answer) : Create::promiseFor($answer);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function listing(string $key, array $items): array
    {
        return [$key => $items, 'meta' => ['pagination' => ['page' => 1, 'next_page' => null, 'total_entries' => count($items)]]];
    }

    /**
     * What a real answer carries next to the inventory: the root password, user data, an
     * environment, a token, SSH keys.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function server(array $overrides = []): array
    {
        return [
            'id' => 42, 'name' => 'web-1', 'status' => 'running', 'created' => '2026-01-02T03:04:05+00:00',
            'datacenter' => ['name' => 'dc-1', 'location' => ['name' => 'loc-1', 'city' => 'Somewhere']],
            'public_net' => ['ipv4' => ['ip' => '192.0.2.10'], 'ipv6' => ['ip' => '2001:db8::/64']],
            'private_net' => [['network' => 11, 'ip' => '10.0.0.2', 'mac_address' => '86:00:00:00:00:01']],
            'server_type' => [
                'name' => 'cx-small', 'description' => 'Small', 'cores' => 2, 'memory' => 4, 'disk' => 40,
                'prices' => [
                    ['location' => 'loc-2', 'price_monthly' => ['net' => '9.0000', 'gross' => '10.7100']],
                    ['location' => 'loc-1', 'price_monthly' => ['net' => '4.1500', 'gross' => '4.9400']],
                ],
            ],
            'image' => ['name' => 'debian-12', 'os_flavor' => 'debian', 'os_version' => '12'],
            'labels' => ['team' => 'blue', 'db_password' => self::CANARY, 'note' => 'password='.self::CANARY],
            'protection' => ['delete' => false, 'rebuild' => false],
            'root_password' => self::CANARY,
            'user_data' => "#cloud-config\nchpasswd:\n  list: |\n    root:".self::CANARY,
            'env' => ['DB_PASSWORD' => self::CANARY],
            'api_token' => self::CANARY,
            'ssh_keys' => [['name' => 'deploy', 'public_key' => 'ssh-ed25519 '.self::CANARY]],
            ...$overrides,
        ];
    }

    /** @return array<string, mixed> */
    private function volume(): array
    {
        return [
            'id' => 7, 'name' => 'data-1', 'status' => 'available', 'size' => 50, 'format' => 'ext4', 'server' => 42,
            'location' => ['name' => 'loc-1'], 'linux_device' => '/dev/disk/by-id/scsi-0HC_Volume_7', 'labels' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function loadBalancer(): array
    {
        return [
            'id' => 9, 'name' => 'lb-1', 'location' => ['name' => 'loc-1'],
            'public_net' => ['ipv4' => ['ip' => '192.0.2.20'], 'ipv6' => ['ip' => '2001:db8:1::1']],
            'load_balancer_type' => ['name' => 'lb11', 'prices' => [['location' => 'loc-1', 'price_monthly' => ['net' => '5.3900']]]],
            'algorithm' => ['type' => 'round_robin'],
            'services' => [['protocol' => 'https', 'http' => ['certificates' => [1], 'sticky_sessions' => true]]],
        ];
    }

    /** @return array<string, mixed> */
    private function floatingIp(): array
    {
        return ['id' => 5, 'name' => '', 'ip' => '192.0.2.30', 'type' => 'ipv4', 'blocked' => false, 'server' => 42, 'home_location' => ['name' => 'loc-1']];
    }

    /** @return list<array<string, mixed>> */
    private function primaryIps(): array
    {
        $datacenter = ['name' => 'dc-1', 'location' => ['name' => 'loc-1']];

        return [
            ['id' => 3, 'name' => 'primary-1', 'ip' => '192.0.2.40', 'type' => 'ipv4', 'blocked' => true, 'assignee_id' => 42, 'assignee_type' => 'server', 'datacenter' => $datacenter],
            ['id' => 4, 'name' => 'primary-v6', 'ip' => '2001:db8:2::/64', 'type' => 'ipv6', 'blocked' => false, 'assignee_id' => 42, 'datacenter' => $datacenter],
        ];
    }
}
