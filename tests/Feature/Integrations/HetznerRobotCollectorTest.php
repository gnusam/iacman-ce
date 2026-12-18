<?php

namespace Tests\Feature\Integrations;

use App\Integrations\HetznerRobot\HetznerRobotIntegration;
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

class HetznerRobotCollectorTest extends TestCase
{
    use RefreshDatabase;

    private const USER = 'robot-user-canary';

    /** The password of the instance, and a secret the API would return: neither may reach the database. */
    private const PASSWORD = 'canary-password-value';

    private const CANARY = 'canary-secret-value';

    /** The web service user and password of a second account. */
    private const SECOND_USER = 'robot-second-canary';

    private const SECOND_PASSWORD = 'canary-second-password';

    protected function setUp(): void
    {
        parent::setUp();

        $this->useShippedIntegrations();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        unset(
            $_SERVER['HETZNER_ROBOT_USER'], $_SERVER['HETZNER_ROBOT_PASSWORD'], $_SERVER['HETZNER_ROBOT_INSTANCES'],
            $_SERVER['HETZNER_ROBOT_SECOND_USER'], $_SERVER['HETZNER_ROBOT_SECOND_PASSWORD'],
        );

        parent::tearDown();
    }

    public function test_without_its_variables_the_integration_is_inactive_and_with_both_active(): void
    {
        $this->assertContains('hetzner_robot', $this->keys($this->registry()->installed()));
        $this->assertNotContains('hetzner_robot', $this->keys($this->registry()->active()));
        $this->assertSame(0, $this->collect());
        $this->assertSame(0, Provider::count());

        $_SERVER['HETZNER_ROBOT_USER'] = self::USER;
        $this->assertNotContains('hetzner_robot', $this->keys($this->registry()->active()), 'a user without a password is incomplete');

        $_SERVER['HETZNER_ROBOT_PASSWORD'] = self::PASSWORD;
        $this->assertContains('hetzner_robot', $this->keys($this->registry()->active()));
    }

    public function test_the_provider_keeps_the_key_and_the_kind_of_the_first_collector(): void
    {
        $this->configure();
        $this->fakeApi();

        $this->collect();

        $provider = Provider::firstOrFail();
        $this->assertSame('hetzner-robot', $provider->key);
        $this->assertSame('hetzner_robot', $provider->kind);
        $this->assertTrue($provider->billable);
    }

    public function test_a_dedicated_server_keeps_the_identifier_and_the_name_rules_of_the_first_collector(): void
    {
        $this->fakeApi();

        $server = $this->resource('robot:1001');

        $this->assertSame('dedicated', $server->type);
        $this->assertSame('dedi-1', $server->name);
        $this->assertSame('ready', $server->status);
        $this->assertSame('FSN1-DC1', $server->region);
        $this->assertSame('192.0.2.50', $server->ipv4);
        $this->assertSame('2001:db8:3::', $server->ipv6);
        $this->assertSame(['product' => 'EX44', 'traffic' => '20 TB', 'paid_until' => '2027-01-31', 'cancelled' => false], $server->specs);
        $this->assertNull($server->monthlyCost);
        $this->assertNull($server->costSource);
        $this->assertNull($server->currency, 'no price, so no currency is claimed');

        $this->assertSame('192.0.2.51', $this->resource('robot:1002')->name, 'an empty name falls back to the IP');
    }

    public function test_only_the_additional_ips_become_resources(): void
    {
        $this->fakeApi();

        $ids = array_map(fn (DiscoveredResource $resource) => $resource->externalId, $this->discover());

        $this->assertContains('robot-ip:192.0.2.60', $ids);
        $this->assertNotContains('robot-ip:192.0.2.50', $ids, 'the main IP of a server is the server');

        $ip = $this->resource('robot-ip:192.0.2.60');
        $this->assertSame('primary_ip', $ip->type);
        $this->assertSame('192.0.2.60', $ip->name);
        $this->assertSame('192.0.2.60', $ip->ipv4);
        $this->assertSame(['server_ip' => '192.0.2.50', 'server_number' => 1001, 'locked' => true], $ip->specs);
        $this->assertNull($ip->monthlyCost);
    }

    public function test_a_storage_box_is_an_object_storage_named_after_its_name_or_its_login(): void
    {
        $this->fakeApi();

        $box = $this->resource('robot-sb:77');
        $this->assertSame('object_storage', $box->type);
        $this->assertSame('backups', $box->name);
        $this->assertSame('FSN1', $box->region);
        $this->assertSame(['product' => 'BX11', 'paid_until' => '2027-01-31'], $box->specs);
        $this->assertNull($box->monthlyCost);

        $this->assertSame('u88888', $this->resource('robot-sb:78')->name);
    }

    public function test_requests_go_to_robot_only_with_basic_authentication_and_never_with_the_password_in_the_url(): void
    {
        $this->fakeApi();

        $this->discover();

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Basic '.base64_encode(self::USER.':'.self::PASSWORD)));
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('robot-ws.your-server.de', parse_url($request->url(), PHP_URL_HOST));
            $this->assertStringNotContainsString(self::PASSWORD, $request->url());
        }
    }

    public function test_an_empty_collection_answered_with_its_own_404_is_an_empty_list(): void
    {
        $this->fakeApi([
            '/server' => self::answer(404, '{"error":{"status":404,"code":"SERVER_NOT_FOUND","message":"No server found"}}'),
            '/ip' => self::answer(404, '{"error":{"status":404,"code":"NOT_FOUND","message":"No IP addresses found"}}'),
            '/storagebox' => self::answer(404, '{"error":{"status":404,"code":"STORAGEBOX_NOT_FOUND","message":"No Storage Boxes found"}}'),
        ]);

        $this->assertSame([], $this->discover());
    }

    public function test_an_empty_list_is_an_empty_list(): void
    {
        $this->fakeApi(['/server' => [], '/ip' => [], '/storagebox' => []]);

        $this->assertSame([], $this->discover());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function failures(): array
    {
        $notFound = fn (string $code) => self::answer(404, '{"error":{"status":404,"code":"'.$code.'"}}');

        return [
            'server error on the servers' => [['/server' => self::answer(500, 'boom')]],
            'bad credentials' => [['/server' => self::answer(401, '{"error":{"status":401,"code":"UNAUTHORIZED"}}')]],
            'rate limited' => [['/ip' => self::answer(403, '{"error":{"status":403,"code":"RATE_LIMIT_EXCEEDED"}}')]],
            'server error on the storage boxes' => [['/storagebox' => self::answer(502, 'boom')]],
            'a 404 that is not the empty collection of that endpoint' => [['/storagebox' => $notFound('NOT_FOUND')]],
            'a 404 with the code of another endpoint' => [['/ip' => $notFound('SERVER_NOT_FOUND')]],
            'a 404 without a body' => [['/server' => self::answer(404, '<html>not found</html>')]],
            'answer that is not JSON' => [['/ip' => self::answer(200, '<html>maintenance</html>')]],
            'an object instead of a list' => [['/server' => ['server' => ['server_number' => 1]]]],
            'an element that is not wrapped' => [['/server' => [['server_number' => 1, 'server_ip' => '192.0.2.50']]]],
            'an element wrapped under another key' => [['/storagebox' => [['server' => ['id' => 1]]]]],
            'a server without number nor IP' => [['/server' => [['server' => ['server_name' => 'nameless']]]]],
            'an IP without an address' => [['/ip' => [['ip' => ['server_ip' => '192.0.2.50']]]]],
            'a storage box without an id' => [['/storagebox' => [['storagebox' => ['name' => 'no-id']]]]],
        ];
    }

    /** @param  array<string, mixed>  $routes */
    #[DataProvider('failures')]
    public function test_an_error_or_a_malformed_answer_throws_instead_of_returning_a_partial_list(array $routes): void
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

    public function test_an_http_error_is_a_request_exception_that_does_not_quote_the_password(): void
    {
        $this->fakeApi(['/storagebox' => self::answer(500, '{"error":{"message":"unavailable"}}')]);

        try {
            $this->discover();
            $this->fail('No exception.');
        } catch (RequestException $error) {
            $this->assertStringNotContainsString(self::PASSWORD, $error->getMessage());
        }
    }

    public function test_a_failed_pass_stores_nothing(): void
    {
        $this->configure();
        $this->fakeApi(['/storagebox' => self::answer(503, '{"error":{"message":"unavailable"}}')]);

        $status = $this->collect();

        $this->assertSame(1, $status);
        $this->assertStringContainsString('collection failed, nothing was stored', Artisan::output());
        $this->assertStringNotContainsString(self::PASSWORD, Artisan::output());
        $this->assertSame(0, Resource::count());
        $this->assertNull(Provider::firstOrFail()->last_collected_at);
    }

    public function test_no_secret_of_the_answer_reaches_the_database(): void
    {
        $this->configure();
        $this->fakeApi();

        $status = $this->collect();

        $this->assertSame(0, $status);
        $this->assertSame(5, Resource::count());

        $stored = json_encode([DB::table('resources')->get(), DB::table('providers')->get(), DB::table('servers')->get()]);
        $this->assertStringNotContainsString(self::CANARY, $stored);
        $this->assertStringNotContainsString(self::PASSWORD, $stored);
        $this->assertStringNotContainsString(self::CANARY, Artisan::output());

        // The whitelist keeps the inventory data...
        $raw = Resource::where('external_id', 'robot:1001')->firstOrFail()->raw;
        $this->assertSame(1001, $raw['server_number']);
        $this->assertSame('EX44', $raw['product']);
        $this->assertSame(['192.0.2.50'], $raw['ip']);
        $this->assertEquals([['ip' => '2001:db8:3::', 'mask' => '64']], $raw['subnet']);

        // ... and leaves out what was never asked for, whatever its name.
        foreach (['root_password', 'rescue', 'ssh_keys', 'authorized_key'] as $field) {
            $this->assertArrayNotHasKey($field, $raw);
        }
        $this->assertArrayNotHasKey('password', Resource::where('external_id', 'robot-sb:77')->firstOrFail()->raw);
        $this->assertArrayNotHasKey('login', Resource::where('external_id', 'robot-sb:77')->firstOrFail()->raw);
        $this->assertStringNotContainsString('u99999', json_encode(DB::table('resources')->get()), 'the login of a Storage Box is not stored');
        $this->assertArrayNotHasKey('separate_mac', Resource::where('external_id', 'robot-ip:192.0.2.60')->firstOrFail()->raw);
    }

    public function test_a_whitelisted_field_that_carries_a_secret_goes_through_the_redactor(): void
    {
        $this->configure();
        $this->fakeApi(['/server' => [['server' => [
            'server_number' => 1003, 'server_ip' => '192.0.2.52', 'server_name' => 'dedi-3',
            'product' => 'password='.self::CANARY, 'status' => 'ready',
        ]]]]);

        $this->collect();

        $this->assertStringNotContainsString(self::CANARY, json_encode(DB::table('resources')->get()));
        $this->assertSame('***', Resource::where('external_id', 'robot:1003')->firstOrFail()->raw['product']);
    }

    private static function answer(int $code, string $body): GuzzleResponse
    {
        return new GuzzleResponse($code, ['Content-Type' => 'application/json'], $body);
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

    public function test_two_accounts_are_two_providers_and_the_same_server_number_in_both_does_not_collide(): void
    {
        $this->configureTwoAccounts();
        $this->fakeTwoAccounts(secondStatus: 200);

        $this->assertSame(0, $this->collect());

        $first = Provider::where('key', 'hetzner-robot')->firstOrFail();
        $second = Provider::where('key', 'hetzner-robot-second')->firstOrFail();
        $this->assertSame(['hetzner_robot', 'hetzner_robot'], [$first->kind, $second->kind]);
        $this->assertSame(2, Provider::count());

        // Both accounts have a server 1001: one row each, told apart by the provider.
        $this->assertSame(5, $first->resources()->count());
        $this->assertSame(1, $second->resources()->count());
        $this->assertSame('dedi-1', $first->resources()->where('external_id', 'robot:1001')->firstOrFail()->name);
        $this->assertSame('dedi-b', $second->resources()->where('external_id', 'robot:1001')->firstOrFail()->name);

        // Each instance signed in with its own login.
        $logins = ['Basic '.base64_encode(self::USER.':'.self::PASSWORD), 'Basic '.base64_encode(self::SECOND_USER.':'.self::SECOND_PASSWORD)];
        foreach (Http::recorded() as [$request]) {
            $this->assertContains($request->header('Authorization')[0], $logins);
        }
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', $logins[1]));

        $stored = json_encode([DB::table('resources')->get(), DB::table('providers')->get()]);
        $this->assertStringNotContainsString(self::SECOND_PASSWORD, $stored);
    }

    public function test_an_account_that_fails_does_not_stop_the_other_one(): void
    {
        $this->configureTwoAccounts();
        $this->fakeTwoAccounts(secondStatus: 401);

        $this->assertSame(1, $this->collect());

        $this->assertNotNull(Provider::where('key', 'hetzner-robot')->firstOrFail()->last_collected_at);
        $this->assertNull(Provider::where('key', 'hetzner-robot-second')->firstOrFail()->last_collected_at);
        $this->assertSame(0, Resource::where('provider_id', Provider::where('key', 'hetzner-robot-second')->value('id'))->count());
        $this->assertStringNotContainsString(self::SECOND_PASSWORD, Artisan::output());
    }

    private function configureTwoAccounts(): void
    {
        $this->configure();
        $_SERVER['HETZNER_ROBOT_INSTANCES'] = 'default,second';
        $_SERVER['HETZNER_ROBOT_SECOND_USER'] = self::SECOND_USER;
        $_SERVER['HETZNER_ROBOT_SECOND_PASSWORD'] = self::SECOND_PASSWORD;
    }

    /** The default account answers as in fakeApi(); the second one has a single server, also numbered 1001. */
    private function fakeTwoAccounts(int $secondStatus): void
    {
        $this->fakeApi(account: function (Request $request) use ($secondStatus) {
            if (! $request->hasHeader('Authorization', 'Basic '.base64_encode(self::SECOND_USER.':'.self::SECOND_PASSWORD))) {
                return null;
            }
            if ($secondStatus !== 200) {
                return Http::response(['error' => ['status' => $secondStatus, 'code' => 'UNAUTHORIZED']], $secondStatus);
            }

            return Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
                '/server' => [['server' => ['server_ip' => '192.0.2.150', 'server_number' => 1001, 'server_name' => 'dedi-b', 'product' => 'EX44', 'dc' => 'FSN1-DC2', 'status' => 'ready', 'cancelled' => false]]],
                '/ip', '/storagebox' => [],
                default => throw new \LogicException("Unexpected request to {$request->url()}"),
            });
        });
    }

    /** @return list<DiscoveredResource> */
    private function discover(): array
    {
        $instance = new InstanceConfig('hetzner_robot', 'default', ['USER' => self::USER, 'PASSWORD' => self::PASSWORD], ['PASSWORD']);

        return (new HetznerRobotIntegration)->collector($instance)->discover();
    }

    private function configure(): void
    {
        $_SERVER['HETZNER_ROBOT_USER'] = self::USER;
        $_SERVER['HETZNER_ROBOT_PASSWORD'] = self::PASSWORD;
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
     * Serves the API from memory. A route is a path and its answer: an array is a 200 JSON
     * answer, a response is returned as it is. The routes not given serve the default account.
     *
     * @param  array<string, mixed>  $routes
     * @param  (\Closure(Request): mixed)|null  $account  answers first for another account (its own login); null passes to the routes
     */
    private function fakeApi(array $routes = [], ?\Closure $account = null): void
    {
        $routes = [
            '/server' => $this->servers(),
            '/ip' => $this->ips(),
            '/storagebox' => $this->storageBoxes(),
            ...$routes,
        ];

        Http::fake(function (Request $request) use ($routes, $account) {
            if ($account !== null && ($other = $account($request)) !== null) {
                return $other;
            }

            $answer = $routes[parse_url($request->url(), PHP_URL_PATH)] ?? throw new \UnexpectedValueException("Unrouted request to {$request->url()}");

            return $answer instanceof GuzzleResponse ? Create::promiseFor($answer) : Http::response($answer);
        });
    }

    /**
     * What a real answer could carry next to the inventory: passwords, keys, a rescue system.
     *
     * @return list<array<string, mixed>>
     */
    private function servers(): array
    {
        return [
            ['server' => [
                'server_ip' => '192.0.2.50', 'server_ipv6_net' => '2001:db8:3::', 'server_number' => 1001, 'server_name' => 'dedi-1',
                'product' => 'EX44', 'dc' => 'FSN1-DC1', 'traffic' => '20 TB', 'status' => 'ready', 'cancelled' => false,
                'paid_until' => '2027-01-31', 'ip' => ['192.0.2.50'], 'subnet' => [['ip' => '2001:db8:3::', 'mask' => '64', 'gateway' => '2001:db8:3::1']],
                'root_password' => self::CANARY,
                'rescue' => ['active' => true, 'password' => self::CANARY],
                'ssh_keys' => [['name' => 'deploy', 'data' => 'ssh-ed25519 '.self::CANARY]],
                'authorized_key' => [['key' => ['data' => self::CANARY]]],
            ]],
            ['server' => [
                'server_ip' => '192.0.2.51', 'server_ipv6_net' => null, 'server_number' => 1002, 'server_name' => '',
                'product' => 'AX102', 'dc' => 'HEL1-DC2', 'traffic' => 'unlimited', 'status' => 'in process', 'cancelled' => true,
                'paid_until' => '2026-12-31',
            ]],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function ips(): array
    {
        return [
            ['ip' => ['ip' => '192.0.2.50', 'server_ip' => '192.0.2.50', 'server_number' => 1001, 'locked' => false]],
            ['ip' => ['ip' => '192.0.2.60', 'server_ip' => '192.0.2.50', 'server_number' => 1001, 'locked' => true, 'separate_mac' => null]],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function storageBoxes(): array
    {
        return [
            ['storagebox' => [
                'id' => 77, 'login' => 'u99999', 'name' => 'backups', 'product' => 'BX11', 'cancelled' => false, 'locked' => false,
                'location' => 'FSN1', 'linked_server' => 1001, 'paid_until' => '2027-01-31', 'password' => self::CANARY,
            ]],
            ['storagebox' => [
                'id' => 78, 'login' => 'u88888', 'name' => '', 'product' => 'BX21', 'cancelled' => false, 'locked' => false,
                'location' => 'HEL1', 'linked_server' => null, 'paid_until' => '2027-03-31',
            ]],
        ];
    }
}
