<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Ovh\OvhIntegration;
use App\Models\Provider;
use App\Models\Resource;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use IacMan\Contracts\Integration;
use IacMan\Data\DiscoveredResource;
use IacMan\Data\InstanceConfig;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

class OvhCollectorTest extends TestCase
{
    use RefreshDatabase;

    private const APP_KEY = 'canary-app-key';

    private const APP_SECRET = 'canary-app-secret';

    private const CONSUMER_KEY = 'canary-consumer-key';

    /** A secret the API would return: it may not reach the database. */
    private const CANARY = 'canary-secret-value';

    private const VARIABLES = [
        'OVH_ENDPOINT', 'OVH_APP_KEY', 'OVH_APP_SECRET', 'OVH_CONSUMER_KEY', 'OVH_HTTP_PROXY',
        'OVH_INSTANCES', 'OVH_SECOND_APP_KEY', 'OVH_SECOND_APP_SECRET', 'OVH_SECOND_CONSUMER_KEY',
    ];

    /** The application key of a second account. */
    private const SECOND_APP_KEY = 'canary-second-app-key';

    /** @var list<RequestInterface> */
    private array $requests = [];

    /** @var list<array<string, mixed>> */
    private array $options = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->useShippedIntegrations();
    }

    protected function tearDown(): void
    {
        foreach (self::VARIABLES as $variable) {
            unset($_SERVER[$variable]);
        }

        parent::tearDown();
    }

    public function test_without_its_variables_the_integration_is_inactive_and_with_the_three_keys_active(): void
    {
        $this->assertContains('ovh', $this->keys($this->registry()->installed()));
        $this->assertNotContains('ovh', $this->keys($this->registry()->active()));
        $this->assertSame(0, $this->collect());
        $this->assertSame(0, Provider::count());

        $_SERVER['OVH_APP_KEY'] = self::APP_KEY;
        $_SERVER['OVH_APP_SECRET'] = self::APP_SECRET;
        $this->assertNotContains('ovh', $this->keys($this->registry()->active()), 'without the consumer key the instance is incomplete');

        $_SERVER['OVH_CONSUMER_KEY'] = self::CONSUMER_KEY;
        $this->assertContains('ovh', $this->keys($this->registry()->active()), 'the endpoint and the proxy are optional');
    }

    public function test_the_provider_keeps_the_key_and_the_kind_of_the_first_collector(): void
    {
        $this->configure();
        $this->fakeApi();

        $this->collect();

        $provider = Provider::firstOrFail();
        $this->assertSame('ovh', $provider->key);
        $this->assertSame('ovh', $provider->kind);
        $this->assertTrue($provider->billable);
    }

    public function test_a_vps_comes_with_its_addresses_and_the_end_of_its_contract(): void
    {
        $this->fakeApi();

        $vps = $this->resource('vps-0001.vps.example.com');

        $this->assertSame('vps', $vps->type);
        $this->assertSame('build-vps', $vps->name);
        $this->assertSame('running', $vps->status);
        $this->assertSame('os-region-1', $vps->region);
        $this->assertSame('192.0.2.70', $vps->ipv4);
        $this->assertSame('2001:db8:4::1', $vps->ipv6);
        $this->assertSame([
            'server_type' => 'vps-2', 'cores' => 2, 'ram_gb' => 4.0, 'disk_gb' => 80,
            'expiration' => '2027-02-01', 'renew_mode' => 'auto', 'service_status' => 'ok',
        ], $vps->specs);
        $this->assertNull($vps->monthlyCost);
        $this->assertNull($vps->costSource);
        $this->assertNull($vps->currency, 'no price, so no currency is claimed');
    }

    public function test_a_vps_without_a_display_name_nor_a_renewal_is_named_after_its_id(): void
    {
        $this->fakeApi();

        $vps = $this->resource('vps-0002.vps.example.com');

        $this->assertSame('vps-0002.vps.example.com', $vps->name);
        $this->assertNull($vps->ipv4);
        $this->assertNull($vps->ipv6);
        $this->assertSame('expired', $vps->specs['service_status']);
        $this->assertNull($vps->specs['renew_mode']);
    }

    public function test_a_dedicated_server_is_named_after_its_reverse_and_has_its_contract(): void
    {
        $this->fakeApi();

        $server = $this->resource('ns0001.example.com');

        $this->assertSame('dedicated', $server->type);
        $this->assertSame('rdns.example.com.', $server->name);
        $this->assertSame('ok', $server->status);
        $this->assertSame('dc1', $server->region);
        $this->assertSame('192.0.2.80', $server->ipv4);
        $this->assertSame(['server_type' => 'advance', 'expiration' => '2027-03-01', 'renew_mode' => 'manual', 'service_status' => 'ok'], $server->specs);
        $this->assertNull($server->monthlyCost);

        $this->assertSame('ns0002.example.com', $this->resource('ns0002.example.com')->name);
    }

    public function test_a_domain_says_who_pays_for_it(): void
    {
        $this->fakeApi();

        $ours = $this->resource('example.com');
        $this->assertSame('domain', $ours->type);
        $this->assertSame('example.com', $ours->name);
        $this->assertSame('ok', $ours->status);
        $this->assertSame('ovh', $ours->region);
        $this->assertSame([
            'registrar' => 'ovh', 'expiration' => '2027-05-05', 'renew_mode' => 'auto', 'delete_at_expiration' => false,
            'service_status' => 'ok', 'creation' => '2020-05-05', 'billing_contact' => 'ab12345-ovh', 'service_id' => 501, 'paid_by_us' => true,
        ], $ours->specs);

        $customers = $this->resource('example.net');
        $this->assertFalse($customers->specs['paid_by_us']);
        $this->assertSame('xx99999-ovh', $customers->specs['billing_contact']);
        $this->assertTrue($customers->specs['delete_at_expiration']);
        $this->assertSame('manual', $customers->specs['renew_mode']);

        $this->assertNull($this->resource('example.org')->specs['paid_by_us'], 'no billing contact: unknown, not "paid by the customer"');
    }

    public function test_the_calls_are_signed_with_the_three_keys_on_the_endpoint_and_through_the_proxy_of_the_instance(): void
    {
        $this->fakeApi();

        $this->discover(['ENDPOINT' => 'ovh-ca', 'HTTP_PROXY' => 'http://192.0.2.9:3128']);

        $signed = array_values(array_filter($this->requests, fn (RequestInterface $request) => $request->hasHeader('X-Ovh-Consumer')));
        $this->assertNotEmpty($signed);
        foreach ($this->requests as $request) {
            $this->assertSame('ca.api.ovh.com', $request->getUri()->getHost());
            $this->assertSame(self::APP_KEY, $request->getHeaderLine('X-Ovh-Application'));
            $this->assertStringNotContainsString(self::APP_SECRET, (string) $request->getUri());
        }
        foreach ($signed as $request) {
            $this->assertSame(self::CONSUMER_KEY, $request->getHeaderLine('X-Ovh-Consumer'));
            $this->assertStringStartsWith('$1$', $request->getHeaderLine('X-Ovh-Signature'));
        }
        foreach ($this->options as $options) {
            $this->assertSame('http://192.0.2.9:3128', $options['proxy']);
            $this->assertSame(30, $options['timeout']);
        }
    }

    public function test_two_accounts_are_two_providers_and_the_same_service_name_in_both_does_not_collide(): void
    {
        $this->configureTwoAccounts();
        $this->fakeTwoAccounts(secondStatus: 200);

        $this->assertSame(0, $this->collect());

        $first = Provider::where('key', 'ovh')->firstOrFail();
        $second = Provider::where('key', 'ovh-second')->firstOrFail();
        $this->assertSame(['ovh', 'ovh'], [$first->kind, $second->kind]);
        $this->assertSame(2, Provider::count());

        // Both accounts have a VPS of the same name: one row each, told apart by the provider.
        $this->assertSame(7, $first->resources()->count());
        $this->assertSame(1, $second->resources()->count());
        $this->assertSame('build-vps', $first->resources()->where('external_id', 'vps-0001.vps.example.com')->firstOrFail()->name);
        $this->assertSame('other-vps', $second->resources()->where('external_id', 'vps-0001.vps.example.com')->firstOrFail()->name);

        // Each instance signed with its own application key.
        foreach ($this->requests as $request) {
            $this->assertContains($request->getHeaderLine('X-Ovh-Application'), [self::APP_KEY, self::SECOND_APP_KEY]);
        }
        $this->assertNotEmpty(array_filter($this->requests, fn (RequestInterface $request) => $request->getHeaderLine('X-Ovh-Application') === self::SECOND_APP_KEY));

        $stored = json_encode([DB::table('resources')->get(), DB::table('providers')->get()]);
        $this->assertStringNotContainsString(self::SECOND_APP_KEY, $stored);
    }

    public function test_an_account_that_fails_does_not_stop_the_other_one(): void
    {
        $this->configureTwoAccounts();
        $this->fakeTwoAccounts(secondStatus: 403);

        $this->assertSame(1, $this->collect());

        $this->assertNotNull(Provider::where('key', 'ovh')->firstOrFail()->last_collected_at);
        $this->assertNull(Provider::where('key', 'ovh-second')->firstOrFail()->last_collected_at);
        $this->assertSame(0, Resource::where('provider_id', Provider::where('key', 'ovh-second')->value('id'))->count());
        $this->assertStringNotContainsString(self::SECOND_APP_KEY, Artisan::output());
    }

    public function test_without_a_proxy_none_is_set(): void
    {
        $this->fakeApi();

        $this->discover();

        $this->assertNotEmpty($this->options);
        foreach ($this->options as $options) {
            $this->assertArrayNotHasKey('proxy', $options);
        }
    }

    public function test_an_empty_account_is_an_empty_list_and_does_not_ask_who_it_is(): void
    {
        $this->fakeApi(['/vps' => [], '/dedicated/server' => [], '/domain' => []]);

        $this->assertSame([], $this->discover());
        foreach ($this->requests as $request) {
            $this->assertNotSame('/1.0/me', $request->getUri()->getPath());
        }
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function failures(): array
    {
        $vps = '/vps/vps-0001.vps.example.com';
        $denied = new Response(403, ['Content-Type' => 'application/json'], '{"message":"This call has not been granted"}');

        return [
            'key without the right on the VPS list' => [['/vps' => $denied]],
            'server error on the VPS list' => [['/vps' => new Response(500, [], 'boom')]],
            'a VPS that cannot be read' => [[$vps => new Response(404, ['Content-Type' => 'application/json'], '{"message":"gone"}')]],
            'the addresses of a VPS' => [["{$vps}/ips" => new Response(500, [], 'boom')]],
            'the contract of a VPS' => [["{$vps}/serviceInfos" => new Response(500, [], 'boom')]],
            'the dedicated server list' => [['/dedicated/server' => new Response(500, [], 'boom')]],
            'a dedicated server that cannot be read' => [['/dedicated/server/ns0002.example.com' => new Response(500, [], 'boom')]],
            'the contract of a dedicated server' => [['/dedicated/server/ns0001.example.com/serviceInfos' => $denied]],
            'the domain list' => [['/domain' => new Response(502, [], 'boom')]],
            'the contract of the last domain' => [['/domain/example.org/serviceInfos' => new Response(500, [], 'boom')]],
            'the identity of the account' => [['/me' => $denied]],
            'the clock of OVH' => [['/auth/time' => new Response(500, [], 'boom')]],
            'network down' => [['/vps' => new ConnectException('cURL error 7: connection refused', new Request('GET', '/'))]],
            'a body that is not JSON' => [['/dedicated/server' => new Response(200, [], '<html>maintenance</html>')]],
            'an empty body for a list' => [['/domain' => new Response(200, [], '')]],
            'an object instead of a list of names' => [['/vps' => ['vps-0001.vps.example.com' => true]]],
            'a name that is not a string' => [['/vps' => ['vps-0001.vps.example.com', 12]]],
            'a list instead of an object' => [[$vps => ['running']]],
            'an empty object' => [["{$vps}/serviceInfos" => new Response(200, [], '{}')]],
        ];
    }

    /** @param  array<string, mixed>  $routes */
    #[DataProvider('failures')]
    public function test_an_error_or_a_malformed_answer_throws_instead_of_skipping_the_service(array $routes): void
    {
        $this->fakeApi($routes);

        try {
            $this->discover();
        } catch (\Throwable $error) {
            $this->assertStringNotContainsString('Unrouted request', $error->getMessage(), 'the test failed for another reason than the one it names');

            return;
        }

        $this->fail('No exception: a partial list was returned.');
    }

    public function test_a_failed_pass_stores_nothing_and_quotes_none_of_the_keys(): void
    {
        $this->configure();
        $this->fakeApi(['/dedicated/server/ns0002.example.com' => new Response(500, [], 'boom')]);

        $status = $this->collect();

        $this->assertSame(1, $status);
        $this->assertStringContainsString('collection failed, nothing was stored', Artisan::output());
        foreach ([self::APP_KEY, self::APP_SECRET, self::CONSUMER_KEY] as $secret) {
            $this->assertStringNotContainsString($secret, Artisan::output());
        }
        $this->assertSame(0, Resource::count());
        $this->assertNull(Provider::firstOrFail()->last_collected_at);
    }

    public function test_no_secret_of_the_answer_reaches_the_database(): void
    {
        $this->configure();
        $this->fakeApi();

        $status = $this->collect();

        $this->assertSame(0, $status);
        $this->assertSame(7, Resource::count());

        $stored = json_encode([DB::table('resources')->get(), DB::table('providers')->get(), DB::table('servers')->get()]);
        foreach ([self::CANARY, self::APP_KEY, self::APP_SECRET, self::CONSUMER_KEY, 'ops@example.com', 'owner@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }

        // The whitelist keeps the inventory data...
        $raw = Resource::where('external_id', 'vps-0001.vps.example.com')->firstOrFail()->raw;
        $this->assertSame('running', $raw['state']);
        $this->assertSame('vps-2', $raw['model']['name']);
        $this->assertSame(['192.0.2.70', '2001:db8:4::1', '192.0.2.71'], $raw['ips']);
        $this->assertSame('ok', $raw['serviceInfos']['status']);
        $this->assertTrue($raw['serviceInfos']['renew']['automatic']);

        // ... and leaves out what was never asked for, whatever its name.
        foreach (['rootPassword', 'sshKey', 'keymap', 'contact'] as $field) {
            $this->assertArrayNotHasKey($field, $raw);
        }
        $dedicated = Resource::where('external_id', 'ns0001.example.com')->firstOrFail()->raw;
        $this->assertSame('debian12_64', $dedicated['os']);
        foreach (['rescueMail', 'rootDevice', 'bootId'] as $field) {
            $this->assertArrayNotHasKey($field, $dedicated);
        }
        $domain = Resource::where('external_id', 'example.com')->firstOrFail()->raw;
        $this->assertSame('ok', $domain['serviceInfos']['status']);
        $this->assertArrayNotHasKey('authInfo', $domain['serviceInfos']);
    }

    public function test_a_whitelisted_field_that_carries_a_secret_goes_through_the_redactor(): void
    {
        $this->configure();
        $this->fakeApi(['/vps/vps-0001.vps.example.com' => [...$this->vps(), 'cluster' => 'password='.self::CANARY]]);

        $this->collect();

        $this->assertStringNotContainsString(self::CANARY, json_encode(DB::table('resources')->get()));
        $this->assertSame('***', Resource::where('external_id', 'vps-0001.vps.example.com')->firstOrFail()->raw['cluster']);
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

    /**
     * @param  array<string, string>  $values  what the environment gives besides the three keys
     * @return list<DiscoveredResource>
     */
    private function discover(array $values = []): array
    {
        $instance = new InstanceConfig('ovh', 'default', [
            'ENDPOINT' => 'ovh-eu', 'HTTP_PROXY' => null,
            'APP_KEY' => self::APP_KEY, 'APP_SECRET' => self::APP_SECRET, 'CONSUMER_KEY' => self::CONSUMER_KEY,
            ...$values,
        ], ['APP_KEY', 'APP_SECRET', 'CONSUMER_KEY']);

        return $this->integration()->collector($instance)->discover();
    }

    private function integration(): OvhIntegration
    {
        return new OvhIntegration($this->handler);
    }

    private function configure(): void
    {
        $_SERVER['OVH_APP_KEY'] = self::APP_KEY;
        $_SERVER['OVH_APP_SECRET'] = self::APP_SECRET;
        $_SERVER['OVH_CONSUMER_KEY'] = self::CONSUMER_KEY;
    }

    private function configureTwoAccounts(): void
    {
        $this->configure();
        $_SERVER['OVH_INSTANCES'] = 'default,second';
        $_SERVER['OVH_SECOND_APP_KEY'] = self::SECOND_APP_KEY;
        $_SERVER['OVH_SECOND_APP_SECRET'] = 'canary-second-app-secret';
        $_SERVER['OVH_SECOND_CONSUMER_KEY'] = 'canary-second-consumer-key';
    }

    /** The default account answers as in fakeApi(); the second one has a single VPS, with the same name. */
    private function fakeTwoAccounts(int $secondStatus): void
    {
        $this->fakeApi(account: function (RequestInterface $request) use ($secondStatus) {
            if ($request->getHeaderLine('X-Ovh-Application') !== self::SECOND_APP_KEY) {
                return null;
            }

            $path = preg_replace('~^/1\.0~', '', $request->getUri()->getPath());
            if ($path === '/auth/time') {
                return new Response(200, [], (string) time());
            }
            if ($secondStatus !== 200) {
                return new Response($secondStatus, ['Content-Type' => 'application/json'], '{"message":"This call has not been granted"}');
            }

            return match ($path) {
                '/vps' => ['vps-0001.vps.example.com'],
                '/vps/vps-0001.vps.example.com' => ['name' => 'vps-0001.vps.example.com', 'displayName' => 'other-vps', 'state' => 'running', 'zone' => 'os-region-2'],
                '/vps/vps-0001.vps.example.com/ips' => ['192.0.2.170'],
                '/vps/vps-0001.vps.example.com/serviceInfos' => $this->serviceInfos('2027-08-01', ['automatic' => true]),
                '/dedicated/server', '/domain' => [],
                default => throw new \UnexpectedValueException("Unrouted request to {$request->getUri()}"),
            };
        });
    }

    private function collect(): int
    {
        $this->registry();

        return Artisan::call('iacman:collect');
    }

    private function registry(): IntegrationRegistry
    {
        // The registry builds the integration through the container: it gets the one that answers from memory.
        $this->app->instance(OvhIntegration::class, $this->integration());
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

    /** @var (\Closure(RequestInterface, array<string, mixed>): PromiseInterface)|null */
    private ?\Closure $handler = null;

    /**
     * Serves the API from memory, behind the real SDK and the real Guzzle stack. A route is a
     * path without the version and its answer: an array is a 200 JSON answer, a response is
     * returned as it is, an exception is what the network throws. A request that is not routed
     * fails the test.
     *
     * @param  array<string, mixed>  $routes
     * @param  (\Closure(RequestInterface): mixed)|null  $account  answers first for another account (its own application key), in the same shape as a route; null passes to the routes
     */
    private function fakeApi(array $routes = [], ?\Closure $account = null): void
    {
        $routes = [
            '/auth/time' => new Response(200, [], (string) time()),
            '/vps' => ['vps-0001.vps.example.com', 'vps-0002.vps.example.com'],
            '/vps/vps-0001.vps.example.com' => $this->vps(),
            '/vps/vps-0001.vps.example.com/ips' => ['192.0.2.70', '2001:db8:4::1', '192.0.2.71'],
            '/vps/vps-0001.vps.example.com/serviceInfos' => $this->serviceInfos('2027-02-01', ['automatic' => true, 'deleteAtExpiration' => false]),
            '/vps/vps-0002.vps.example.com' => ['name' => 'vps-0002.vps.example.com', 'displayName' => '', 'state' => 'stopped', 'zone' => 'os-region-2', 'model' => ['name' => 'vps-1']],
            '/vps/vps-0002.vps.example.com/ips' => [],
            '/vps/vps-0002.vps.example.com/serviceInfos' => ['status' => 'expired', 'expiration' => '2026-11-30'],
            '/dedicated/server' => ['ns0001.example.com', 'ns0002.example.com'],
            '/dedicated/server/ns0001.example.com' => [
                'name' => 'ns0001.example.com', 'reverse' => 'rdns.example.com.', 'state' => 'ok', 'datacenter' => 'dc1',
                'ip' => '192.0.2.80', 'commercialRange' => 'advance', 'rack' => 'R1', 'os' => 'debian12_64',
                'rescueMail' => 'ops@example.com', 'rootDevice' => '/dev/sda', 'bootId' => 1,
            ],
            '/dedicated/server/ns0001.example.com/serviceInfos' => $this->serviceInfos('2027-03-01', ['automatic' => false, 'deleteAtExpiration' => false]),
            '/dedicated/server/ns0002.example.com' => ['name' => 'ns0002.example.com', 'reverse' => null, 'state' => 'hacked', 'datacenter' => 'dc2', 'ip' => '192.0.2.81'],
            '/dedicated/server/ns0002.example.com/serviceInfos' => ['status' => 'ok', 'expiration' => '2027-04-01', 'renew' => ['automatic' => true]],
            '/me' => ['nichandle' => 'ab12345-ovh', 'email' => 'owner@example.com', 'firstname' => 'Ada', 'name' => 'Lovelace'],
            '/domain' => ['example.com', 'example.net', 'example.org'],
            '/domain/example.com/serviceInfos' => [
                ...$this->serviceInfos('2027-05-05', ['automatic' => true, 'deleteAtExpiration' => false]),
                'creation' => '2020-05-05', 'serviceId' => 501, 'contactBilling' => 'ab12345-ovh', 'authInfo' => self::CANARY,
            ],
            '/domain/example.net/serviceInfos' => [
                ...$this->serviceInfos('2027-06-06', ['automatic' => false, 'deleteAtExpiration' => true]),
                'serviceId' => 502, 'contactBilling' => 'xx99999-ovh',
            ],
            '/domain/example.org/serviceInfos' => ['status' => 'ok', 'expiration' => '2027-07-07', 'creation' => '2021-07-07', 'renew' => ['automatic' => true], 'serviceId' => 503],
            ...$routes,
        ];

        $this->requests = [];
        $this->options = [];
        $this->handler = function (RequestInterface $request, array $options) use ($routes, $account) {
            $this->requests[] = $request;
            $this->options[] = $options;

            $path = preg_replace('~^/1\.0~', '', $request->getUri()->getPath());
            $answer = $account !== null ? $account($request) : null;
            $answer ??= array_key_exists($path, $routes) ? $routes[$path] : throw new \UnexpectedValueException("Unrouted request to {$request->getUri()}");

            return match (true) {
                $answer instanceof \Throwable => Create::rejectionFor($answer),
                $answer instanceof Response => Create::promiseFor($answer),
                default => Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode($answer))),
            };
        };
    }

    /**
     * What a real answer could carry next to the inventory.
     *
     * @return array<string, mixed>
     */
    private function vps(): array
    {
        return [
            'name' => 'vps-0001.vps.example.com', 'displayName' => 'build-vps', 'state' => 'running', 'zone' => 'os-region-1',
            'vcore' => 2, 'memoryLimit' => 4096, 'offerType' => 'ssd', 'cluster' => 'cluster-1', 'keymap' => 'fr',
            'model' => ['name' => 'vps-2', 'offer' => 'VPS 2', 'version' => '2019v1', 'memory' => 4096, 'disk' => 80, 'vcore' => 2],
            'rootPassword' => self::CANARY,
            'sshKey' => ['name' => 'deploy', 'key' => 'ssh-ed25519 '.self::CANARY],
            'contact' => 'owner@example.com',
        ];
    }

    /**
     * @param  array<string, bool>  $renew
     * @return array<string, mixed>
     */
    private function serviceInfos(string $expiration, array $renew): array
    {
        return [
            'status' => 'ok', 'expiration' => $expiration, 'creation' => '2024-02-01', 'serviceId' => 100,
            'contactAdmin' => 'ab12345-ovh', 'contactBilling' => 'ab12345-ovh', 'contactTech' => 'ab12345-ovh',
            'renew' => [...$renew, 'forced' => false, 'period' => 12],
            'canDeleteAtExpiration' => true,
        ];
    }
}
