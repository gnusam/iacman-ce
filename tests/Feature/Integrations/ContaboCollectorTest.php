<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Contabo\ContaboIntegration;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ContaboCollectorTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'client-id-canary';

    private const CLIENT_SECRET = 'canary-client-secret';

    private const API_USER = 'api-user@example.com';

    private const API_PASSWORD = 'canary-api-password';

    /** What the OAuth2 endpoint hands out: it may be neither stored nor cached. */
    private const ACCESS_TOKEN = 'canary-access-token';

    /** A secret the API would return: it may not reach the database. */
    private const CANARY = 'canary-secret-value';

    private const SECOND_CLIENT_ID = 'client-id-second';

    private const SECOND_CLIENT_SECRET = 'canary-second-secret';

    private const SECOND_API_USER = 'second-user@example.com';

    private const SECOND_API_PASSWORD = 'canary-second-password';

    private const SECOND_ACCESS_TOKEN = 'canary-second-access-token';

    private const VARIABLES = [
        'CONTABO_CLIENT_ID', 'CONTABO_CLIENT_SECRET', 'CONTABO_API_USER', 'CONTABO_API_PASSWORD', 'CONTABO_INSTANCES',
        'CONTABO_2_CLIENT_ID', 'CONTABO_2_CLIENT_SECRET', 'CONTABO_2_API_USER', 'CONTABO_2_API_PASSWORD',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->useShippedIntegrations();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach (self::VARIABLES as $variable) {
            unset($_SERVER[$variable]);
        }

        parent::tearDown();
    }

    public function test_without_its_variables_the_integration_is_inactive_and_with_the_four_active(): void
    {
        $this->assertContains('contabo', $this->keys($this->registry()->installed()));
        $this->assertNotContains('contabo', $this->keys($this->registry()->active()));
        $this->assertSame(0, $this->collect());
        $this->assertSame(0, Provider::count());

        foreach (['CLIENT_ID' => self::CLIENT_ID, 'CLIENT_SECRET' => self::CLIENT_SECRET, 'API_USER' => self::API_USER] as $name => $value) {
            $_SERVER["CONTABO_{$name}"] = $value;
            $this->assertNotContains('contabo', $this->keys($this->registry()->active()), "without the password, after {$name}");
        }

        $_SERVER['CONTABO_API_PASSWORD'] = self::API_PASSWORD;
        $this->assertContains('contabo', $this->keys($this->registry()->active()));
    }

    public function test_the_provider_keeps_the_key_and_the_kind_of_the_first_collector(): void
    {
        $this->configure();
        $this->fakeApi();

        $this->collect();

        $provider = Provider::firstOrFail();
        $this->assertSame('contabo', $provider->key);
        $this->assertSame('contabo', $provider->kind);
        $this->assertTrue($provider->billable);
    }

    public function test_two_accounts_are_two_providers_and_the_same_instance_id_in_both_does_not_collide(): void
    {
        $this->configure();
        $_SERVER['CONTABO_INSTANCES'] = 'default,2';
        $_SERVER['CONTABO_2_CLIENT_ID'] = self::SECOND_CLIENT_ID;
        $_SERVER['CONTABO_2_CLIENT_SECRET'] = self::SECOND_CLIENT_SECRET;
        $_SERVER['CONTABO_2_API_USER'] = self::SECOND_API_USER;
        $_SERVER['CONTABO_2_API_PASSWORD'] = self::SECOND_API_PASSWORD;
        $this->fakeApi(second: [$this->vpsItem(['displayName' => 'vps-other', 'status' => 'stopped'])]);

        $this->assertSame(0, $this->collect());

        $first = Provider::where('key', 'contabo')->firstOrFail();
        $second = Provider::where('key', 'contabo-2')->firstOrFail();
        $this->assertSame(['contabo', 'contabo'], [$first->kind, $second->kind]);
        $this->assertSame(2, Provider::count());

        $this->assertSame(3, $first->resources()->count());
        $this->assertSame(1, $second->resources()->count());
        $this->assertSame('vps-main', $first->resources()->where('external_id', '1001')->firstOrFail()->name);
        $this->assertSame('vps-other', $second->resources()->where('external_id', '1001')->firstOrFail()->name);
        $this->assertSame('stopped', $second->resources()->where('external_id', '1001')->firstOrFail()->status);

        // Each account logged in with its own four values and listed with its own token.
        $logins = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/openid-connect/token'));
        $this->assertCount(2, $logins);
        $users = array_values(array_map(fn (array $pair) => $pair[0]['username'], $logins->all()));
        $this->assertEqualsCanonicalizing([self::API_USER, self::SECOND_API_USER], $users);
        foreach ($logins as [$request]) {
            $secondLogin = $request['client_id'] === self::SECOND_CLIENT_ID;
            $this->assertSame($secondLogin ? self::SECOND_CLIENT_SECRET : self::CLIENT_SECRET, $request['client_secret']);
            $this->assertSame($secondLogin ? self::SECOND_API_PASSWORD : self::API_PASSWORD, $request['password']);
        }
        foreach (Http::recorded(fn (Request $request) => ! str_ends_with($request->url(), '/openid-connect/token')) as [$request]) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.self::SECOND_ACCESS_TOKEN) || $request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN));
        }

        $stored = json_encode([DB::table('resources')->get(), DB::table('providers')->get()]);
        foreach ([self::SECOND_CLIENT_SECRET, self::SECOND_API_PASSWORD, self::SECOND_ACCESS_TOKEN] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
    }

    public function test_an_account_that_fails_does_not_stop_the_other_one(): void
    {
        $this->configure();
        $_SERVER['CONTABO_INSTANCES'] = 'default,2';
        $_SERVER['CONTABO_2_CLIENT_ID'] = self::SECOND_CLIENT_ID;
        $_SERVER['CONTABO_2_CLIENT_SECRET'] = self::SECOND_CLIENT_SECRET;
        $_SERVER['CONTABO_2_API_USER'] = self::SECOND_API_USER;
        $_SERVER['CONTABO_2_API_PASSWORD'] = self::SECOND_API_PASSWORD;
        // The login of the second account is refused; the first one lists a single VPS.
        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/openid-connect/token')) {
                return $request['client_id'] === self::SECOND_CLIENT_ID
                    ? Http::response('{"error":"invalid_grant"}', 401)
                    : Http::response(['access_token' => self::ACCESS_TOKEN]);
            }

            return Http::response(['data' => [$this->vpsItem()], '_pagination' => ['size' => 100, 'totalElements' => 1, 'totalPages' => 1, 'page' => 1]]);
        });

        $this->assertSame(1, $this->collect());

        $this->assertNotNull(Provider::where('key', 'contabo')->firstOrFail()->last_collected_at);
        $this->assertNull(Provider::where('key', 'contabo-2')->firstOrFail()->last_collected_at);
        $this->assertSame(1, Resource::count());
    }

    public function test_a_vps_comes_with_its_addresses_and_its_specs_and_no_price(): void
    {
        $this->fakeApi();

        $vps = $this->resource('1001');

        $this->assertSame('vps', $vps->type);
        $this->assertSame('vps-main', $vps->name);
        $this->assertSame('running', $vps->status);
        $this->assertSame('EU', $vps->region);
        $this->assertSame('192.0.2.90', $vps->ipv4);
        $this->assertSame('2001:db8:5::1', $vps->ipv6);
        $this->assertSame(['product_id' => 'V45', 'cores' => 4, 'ram_gb' => 8.0, 'disk_gb' => 200.0], $vps->specs);
        $this->assertNull($vps->monthlyCost);
        $this->assertNull($vps->costSource);
        $this->assertNull($vps->currency, 'no price, so no currency is claimed');
    }

    public function test_a_cost_typed_by_hand_keeps_its_currency_and_its_source_on_the_next_pass(): void
    {
        $this->configure();
        $this->fakeApi();
        $this->collect();
        Resource::where('external_id', '1001')->update(['monthly_cost' => '20.00', 'currency' => 'USD', 'cost_source' => 'manual']);

        $this->assertSame(0, $this->collect());

        $vps = Resource::where('external_id', '1001')->firstOrFail();
        $this->assertSame('20.00', $vps->monthly_cost);
        $this->assertSame('USD', $vps->currency);
        $this->assertSame('manual', $vps->cost_source);
    }

    public function test_a_vps_without_a_display_name_takes_its_name_then_its_id_and_a_sparse_one_is_listed(): void
    {
        $this->fakeApi();

        $named = $this->resource('1002');
        $this->assertSame('vps-spare', $named->name);
        $this->assertNull($named->ipv4);
        $this->assertNull($named->ipv6);
        $this->assertSame(['product_id' => null, 'cores' => null, 'ram_gb' => null, 'disk_gb' => null], $named->specs);

        $this->assertSame('1003', $this->resource('1003')->name);
    }

    public function test_the_token_is_asked_for_on_every_pass_sent_in_a_header_and_kept_nowhere(): void
    {
        $this->fakeApi();

        $this->discover();
        $this->discover();

        $form = fn (Request $request) => $request->url() === 'https://auth.contabo.com/auth/realms/contabo/protocol/openid-connect/token';
        $this->assertCount(2, Http::recorded($form), 'one token request per pass, never reused');
        Http::assertSent(fn (Request $request) => $form($request)
            && $request->isForm()
            && $request['grant_type'] === 'password'
            && $request['client_id'] === self::CLIENT_ID
            && $request['client_secret'] === self::CLIENT_SECRET
            && $request['username'] === self::API_USER
            && $request['password'] === self::API_PASSWORD);

        $ids = [];
        foreach (Http::recorded(fn (Request $request) => ! $form($request)) as [$request]) {
            $this->assertSame('api.contabo.com', parse_url($request->url(), PHP_URL_HOST));
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN));
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $request->header('x-request-id')[0]);
            $this->assertStringNotContainsString(self::ACCESS_TOKEN, $request->url());
            $ids[] = $request->header('x-request-id')[0];
        }
        $this->assertSame($ids, array_unique($ids), 'a new request id per call');

        $this->assertNull(Cache::get('contabo_token'));
        $this->assertSame([], DB::table('cache')->get()->all());
    }

    public function test_every_page_is_read(): void
    {
        $instances = array_map(fn (int $id) => $this->vpsItem(['instanceId' => $id, 'displayName' => "vps-{$id}"]), range(2001, 2101));
        $this->fakeApi(['instances' => $instances]);

        $found = $this->discover();

        $this->assertCount(101, $found);
        Http::assertSent(fn (Request $request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/compute/instances') && (int) $request['page'] === 2 && (int) $request['size'] === 100);
    }

    public function test_an_empty_account_is_an_empty_list(): void
    {
        $this->fakeApi(['instances' => []]);

        $this->assertSame([], $this->discover());
    }

    /** A raw answer, for the data providers: the Http facade does not exist yet when they run. */
    private static function answer(int $code, string $body): GuzzleResponse
    {
        return new GuzzleResponse($code, ['Content-Type' => 'application/json'], $body);
    }

    /** @return array<string, array{array<string, mixed>, class-string<\Throwable>}> */
    public static function failures(): array
    {
        $page = fn (array $data, int $pages = 1, ?int $total = null) => ['data' => $data, '_pagination' => ['size' => 100, 'totalElements' => $total ?? count($data), 'totalPages' => $pages, 'page' => 1]];
        $item = ['instanceId' => 1, 'displayName' => 'a'];

        return [
            'bad credentials' => [['token' => self::answer(401, '{"error":"invalid_grant"}')], RequestException::class],
            'token endpoint down' => [['token' => self::answer(503, 'boom')], RequestException::class],
            'answer without an access token' => [['token' => ['expires_in' => 300]], \RuntimeException::class],
            'token that is not a string' => [['token' => ['access_token' => ['x']]], \RuntimeException::class],
            'token rejected by the API' => [['list' => [self::answer(401, '{"message":"unauthorized"}')]], RequestException::class],
            'rate limited' => [['list' => [self::answer(429, '{"message":"slow down"}')]], RequestException::class],
            'error on the second page' => [['list' => [$page([$item], 2, 2), self::answer(502, 'boom')]], RequestException::class],
            'answer that is not JSON' => [['list' => [self::answer(200, '<html>maintenance</html>')]], \RuntimeException::class],
            'data missing' => [['list' => [['_pagination' => ['totalPages' => 1, 'totalElements' => 0]]]], \RuntimeException::class],
            'pagination missing' => [['list' => [['data' => [$item]]]], \RuntimeException::class],
            'item without an instance id' => [['list' => [$page([['displayName' => 'a']])]], \RuntimeException::class],
            'fewer instances than announced' => [['list' => [$page([$item], 1, 3)]], \RuntimeException::class],
            'last page announced too early' => [['list' => [$page([$item], 1, 2)]], \RuntimeException::class],
        ];
    }

    /**
     * @param  array<string, mixed>  $routes
     * @param  class-string<\Throwable>  $exception
     */
    #[DataProvider('failures')]
    public function test_an_error_a_malformed_answer_or_an_incomplete_pagination_throws_instead_of_returning_a_partial_list(array $routes, string $exception): void
    {
        $this->fakeApi($routes);

        $this->expectException($exception);

        $this->discover();
    }

    public function test_a_failed_pass_stores_nothing_and_quotes_none_of_the_credentials(): void
    {
        $this->configure();
        $this->fakeApi(['list' => [self::answer(500, '{"message":"unavailable"}')]]);

        $status = $this->collect();

        $this->assertSame(1, $status);
        $this->assertStringContainsString('collection failed, nothing was stored', Artisan::output());
        foreach ([self::CLIENT_SECRET, self::API_PASSWORD, self::ACCESS_TOKEN] as $secret) {
            $this->assertStringNotContainsString($secret, Artisan::output());
        }
        $this->assertSame(0, Resource::count());
        $this->assertNull(Provider::firstOrFail()->last_collected_at);
    }

    public function test_a_refused_login_does_not_quote_the_credentials(): void
    {
        $this->configure();
        $this->fakeApi(['token' => self::answer(401, '{"error":"invalid_grant"}')]);

        $this->assertSame(1, $this->collect());

        foreach ([self::CLIENT_SECRET, self::API_PASSWORD] as $secret) {
            $this->assertStringNotContainsString($secret, Artisan::output());
        }
    }

    public function test_no_secret_of_the_answer_reaches_the_database(): void
    {
        $this->configure();
        $this->fakeApi();

        $status = $this->collect();

        $this->assertSame(0, $status);
        $this->assertSame(3, Resource::count());

        $stored = json_encode([DB::table('resources')->get(), DB::table('providers')->get(), DB::table('servers')->get(), DB::table('cache')->get()]);
        foreach ([self::CANARY, self::ACCESS_TOKEN, self::CLIENT_SECRET, self::API_PASSWORD] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        $this->assertStringNotContainsString(self::CANARY, Artisan::output());

        // The whitelist keeps the inventory data...
        $raw = Resource::where('external_id', '1001')->firstOrFail()->raw;
        $this->assertSame(1001, $raw['instanceId']);
        $this->assertSame('V45', $raw['productId']);
        $this->assertSame('192.0.2.90', $raw['ipConfig']['v4']['ip']);
        $this->assertSame('192.0.2.91', $raw['additionalIps'][0]['v4']['ip']);
        $this->assertEquals([['id' => 7, 'quantity' => 1]], $raw['addOns']);

        // ... and leaves out what was never asked for, whatever its name.
        foreach (['sshKeys', 'macAddress', 'defaultUser', 'rootPassword', 'password', 'env', 'api_token', 'userData'] as $field) {
            $this->assertArrayNotHasKey($field, $raw);
        }
        $this->assertArrayNotHasKey('gateway', $raw['ipConfig']['v4']);
        $this->assertArrayNotHasKey('gateway', $raw['additionalIps'][0]['v4']);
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
        $instance = new InstanceConfig('contabo', 'default', [
            'CLIENT_ID' => self::CLIENT_ID, 'CLIENT_SECRET' => self::CLIENT_SECRET,
            'API_USER' => self::API_USER, 'API_PASSWORD' => self::API_PASSWORD,
        ], ['CLIENT_SECRET', 'API_PASSWORD']);

        return (new ContaboIntegration)->collector($instance)->discover();
    }

    private function configure(): void
    {
        $_SERVER['CONTABO_CLIENT_ID'] = self::CLIENT_ID;
        $_SERVER['CONTABO_CLIENT_SECRET'] = self::CLIENT_SECRET;
        $_SERVER['CONTABO_API_USER'] = self::API_USER;
        $_SERVER['CONTABO_API_PASSWORD'] = self::API_PASSWORD;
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
     * Serves the API from memory. `token` is the answer of the OAuth2 endpoint, `list` the
     * pages of the list (a response is returned as it is, an array is a 200 answer), or
     * `instances` a list that is cut into pages of the requested size as the real API does.
     * The second account (client id SECOND_CLIENT_ID) gets its own access token and the
     * instances of `$second`, none by default.
     *
     * @param  array<string, mixed>  $routes
     * @param  list<array<string, mixed>>  $second
     */
    private function fakeApi(array $routes = [], array $second = []): void
    {
        $routes = [
            'token' => ['access_token' => self::ACCESS_TOKEN, 'expires_in' => 300, 'token_type' => 'Bearer'],
            'instances' => [
                $this->vpsItem(),
                $this->vpsItem(['instanceId' => 1002, 'displayName' => '', 'name' => 'vps-spare', 'ipConfig' => [], 'productId' => null, 'cpuCores' => null, 'ramMb' => null, 'diskMb' => null, 'additionalIps' => [], 'addOns' => []]),
                ['instanceId' => 1003, 'status' => 'provisioning'],
            ],
            ...$routes,
        ];

        Http::fake(function (Request $request) use ($routes, $second) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if (str_ends_with($path, '/openid-connect/token')) {
                $token = $request['client_id'] === self::SECOND_CLIENT_ID ? ['access_token' => self::SECOND_ACCESS_TOKEN, 'expires_in' => 300] : $routes['token'];

                return $token instanceof GuzzleResponse ? Create::promiseFor($token) : Http::response($token);
            }
            if ($path !== '/v1/compute/instances') {
                throw new \LogicException("Unexpected request to {$request->url()}");
            }

            $page = (int) $request['page'];

            if (isset($routes['list'])) {
                $answer = $routes['list'][$page - 1] ?? throw new \LogicException("No page for {$request->url()}");

                return $answer instanceof GuzzleResponse ? Create::promiseFor($answer) : Http::response($answer);
            }

            $all = $request->hasHeader('Authorization', 'Bearer '.self::SECOND_ACCESS_TOKEN) ? $second : $routes['instances'];
            $size = (int) $request['size'];

            return Http::response([
                'data' => array_slice($all, ($page - 1) * $size, $size),
                '_pagination' => ['size' => $size, 'totalElements' => count($all), 'totalPages' => max(1, (int) ceil(count($all) / $size)), 'page' => $page],
            ]);
        });
    }

    /**
     * What a real answer carries next to the inventory: the SSH keys, the default login, a secret.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function vpsItem(array $overrides = []): array
    {
        return [
            'tenantId' => 'DE', 'customerId' => 'C1', 'instanceId' => 1001, 'name' => 'vmi1001', 'displayName' => 'vps-main',
            'dataCenter' => 'DC-1', 'region' => 'EU', 'regionName' => 'European Union', 'productId' => 'V45', 'productName' => 'VPS L',
            'productType' => 'ssd', 'osType' => 'Linux', 'imageId' => 'b1f2c3d4-0000-4000-8000-000000000000', 'status' => 'running',
            'cpuCores' => 4, 'ramMb' => '8192', 'diskMb' => 204800, 'createdDate' => '2026-01-02T03:04:05.000Z', 'cancelDate' => '2027-01-02',
            'ipConfig' => [
                'v4' => ['ip' => '192.0.2.90', 'netmaskCidr' => 22, 'gateway' => '192.0.2.1'],
                'v6' => ['ip' => '2001:db8:5::1', 'netmaskCidr' => 64, 'gateway' => 'fe80::1'],
            ],
            'additionalIps' => [['v4' => ['ip' => '192.0.2.91', 'netmaskCidr' => 22, 'gateway' => '192.0.2.1']]],
            'addOns' => [['id' => 7, 'quantity' => 1]],
            'macAddress' => '00:00:5e:00:53:01', 'defaultUser' => 'root', 'sshKeys' => [11, 12],
            'rootPassword' => self::CANARY, 'password' => self::CANARY, 'env' => ['DB_PASSWORD' => self::CANARY],
            'api_token' => self::CANARY, 'userData' => "#cloud-config\nchpasswd:\n  list: |\n    root:".self::CANARY,
            ...$overrides,
        ];
    }
}
