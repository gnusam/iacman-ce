<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Dokploy\DokployIntegration;
use App\Models\Provider;
use App\Models\Resource;
use App\Models\Server;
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

class DokployCollectorTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://dokploy.example.com/api';

    private const API_KEY = 'canary-api-key';

    private const SECOND_URL = 'https://other.example.com';

    private const SECOND_API_KEY = 'canary-second-api-key';

    private const VARIABLES = [
        'DOKPLOY_URL', 'DOKPLOY_API_KEY', 'DOKPLOY_SERVER', 'DOKPLOY_INSTANCES',
        'DOKPLOY_OTHER_URL', 'DOKPLOY_OTHER_API_KEY', 'DOKPLOY_OTHER_SERVER',
    ];

    /**
     * Everything a detail answer carries next to the inventory, each under its own canary, so that
     * a failure names the field that leaked.
     *
     * @var list<string>
     */
    private const SECRET_FIELDS = [
        'env', 'buildArgs', 'buildSecrets', 'composeFile', 'registryPassword', 'databasePassword', 'refreshToken',
        'customGitSSHKey', 'gitUrlLogin', 'gitUrlQuery', 'serverSshKey', 'mountContent', 'deploymentLog', 'deploymentError',
        'projectEnv', 'registryObject', 'imageLogin', 'githubToken',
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

    public function test_without_its_variables_the_integration_is_inactive_and_the_server_is_optional(): void
    {
        $this->assertContains('dokploy', $this->keys($this->registry()->installed()));
        $this->assertNotContains('dokploy', $this->keys($this->registry()->active()));
        $this->assertSame(0, $this->collect());
        $this->assertSame(0, Provider::count());

        $_SERVER['DOKPLOY_URL'] = self::URL;
        $this->assertNotContains('dokploy', $this->keys($this->registry()->active()), 'without the key');

        $_SERVER['DOKPLOY_API_KEY'] = self::API_KEY;
        $this->assertContains('dokploy', $this->keys($this->registry()->active()), 'DOKPLOY_SERVER is optional');
    }

    public function test_the_default_instance_keeps_the_key_the_kind_and_is_not_billable(): void
    {
        $this->configure();
        $this->fakeApi();

        $this->collect();

        $provider = Provider::firstOrFail();
        $this->assertSame('dokploy', $provider->key);
        $this->assertSame('dokploy', $provider->kind);
        $this->assertFalse($provider->billable);
    }

    public function test_an_application_and_a_compose_are_hosted_apps_with_their_inventory(): void
    {
        $found = $this->discover();

        $this->assertSame(['compose:cmp1', 'application:app1'], array_map(fn (DiscoveredResource $resource) => $resource->externalId, $found));

        $compose = $found[0];
        $this->assertSame('hosted_app', $compose->type);
        $this->assertSame('portal', $compose->name);
        $this->assertSame('done', $compose->status);
        $this->assertNull($compose->monthlyCost);
        $this->assertSame([
            'kind' => 'compose',
            'project' => 'Shop',
            'stage' => 'production',
            'app_name' => 'shop-portal-abc123',
            'source_type' => 'git',
            'repository' => 'https://git.example.com/team/portal.git',
            'branch' => 'main',
            'auto_deploy' => true,
            'hosts' => ['portal.example.com', 'extra.example.com', 'www.portal.example.com'],
            'services' => ['registry.example.com/portal:1.2', 'mariadb:11', 'registry.example.com/private:1'],
            'last_deployed_at' => '2026-03-02T10:00:00.000Z',
            'last_deployment_status' => 'done',
            'created_at' => '2026-01-02T03:04:05.000Z',
            'dokploy_project_id' => 'prj1',
        ], $compose->specs);

        $application = $found[1];
        $this->assertSame('api', $application->name);
        $this->assertSame('running', $application->status);
        $this->assertSame('github', $application->specs['source_type']);
        $this->assertSame('acme/api', $application->specs['repository'], 'the owner is put in front of a bare repository name');
        $this->assertSame([], $application->specs['services']);
        $this->assertNull($application->specs['last_deployed_at']);
    }

    public function test_requests_go_to_the_documented_api_with_the_key_in_a_header(): void
    {
        $this->discover();

        $paths = [];
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('GET', $request->method());
            $this->assertTrue($request->hasHeader('x-api-key', self::API_KEY));
            $this->assertStringNotContainsString(self::API_KEY, $request->url());
            $paths[] = parse_url($request->url(), PHP_URL_PATH).'?'.(string) parse_url($request->url(), PHP_URL_QUERY);
        }

        $this->assertSame(['/api/project.all?', '/api/compose.one?composeId=cmp1', '/api/application.one?applicationId=app1'], $paths);
    }

    public function test_the_url_may_or_may_not_end_with_the_api_path(): void
    {
        $this->fakeApi();

        $this->assertCount(2, $this->discover('https://dokploy.example.com/'));
        $this->assertCount(2, $this->discover('https://dokploy.example.com/api/'));
    }

    public function test_no_server_is_chosen_by_default(): void
    {
        // A server that an earlier default would have picked.
        Server::factory()->create(['name' => 'main']);
        $this->configure();
        $this->fakeApi();

        $this->assertNull($this->discover()[0]->hostedOnServer);
        $this->collect();

        $this->assertSame(2, Resource::count());
        $this->assertSame(0, Resource::whereNotNull('hosted_on_server_id')->count());
    }

    public function test_the_named_server_links_the_resources_and_an_unknown_one_creates_nothing(): void
    {
        $server = Server::factory()->create(['name' => 'web-1']);
        $this->configure(['DOKPLOY_SERVER' => 'web-1']);
        $this->fakeApi();

        $this->collect();

        $this->assertSame([$server->id, $server->id], Resource::orderBy('id')->pluck('hosted_on_server_id')->all());

        $_SERVER['DOKPLOY_SERVER'] = 'web-9';
        $this->collect();

        $this->assertSame(0, Resource::whereNotNull('hosted_on_server_id')->count());
        $this->assertSame(['web-1'], Server::pluck('name')->all());
    }

    public function test_no_secret_of_the_answers_reaches_the_database(): void
    {
        $this->configure();
        $this->fakeApi();

        $status = $this->collect();

        $this->assertSame(0, $status);
        $this->assertSame(2, Resource::count());

        $stored = json_encode([DB::table('resources')->get(), DB::table('providers')->get(), DB::table('servers')->get(), DB::table('cache')->get()]);
        foreach (self::SECRET_FIELDS as $field) {
            $this->assertStringNotContainsString($this->canary($field), $stored, "the content of \"{$field}\" is stored");
            $this->assertStringNotContainsString($this->canary($field), Artisan::output());
        }
        $this->assertStringNotContainsString(self::API_KEY, $stored);

        // The whitelist keeps the inventory data...
        $raw = Resource::where('external_id', 'compose:cmp1')->firstOrFail()->raw;
        $this->assertSame('cmp1', $raw['composeId']);
        $this->assertSame('shop-portal-abc123', $raw['appName']);
        $this->assertSame('portal.example.com', $raw['domains'][0]['host']);
        $this->assertSame(['error', 'done'], array_column($raw['deployments'], 'status'));

        // ... and leaves out what was never asked for, whatever its name.
        foreach (['env', 'buildArgs', 'buildSecrets', 'composeFile', 'refreshToken', 'customGitUrl', 'customGitSSHKey', 'registry', 'server', 'mounts', 'environment', 'githubToken', 'databasePassword'] as $field) {
            $this->assertArrayNotHasKey($field, $raw);
        }
        $this->assertArrayNotHasKey('logPath', $raw['deployments'][0]);
        $this->assertArrayNotHasKey('errorMessage', $raw['deployments'][0]);
        $this->assertArrayNotHasKey('certificateType', $raw['domains'][0]);

        // The repository comes back without its login and its query.
        $this->assertSame('https://git.example.com/team/portal.git', Resource::where('external_id', 'compose:cmp1')->firstOrFail()->specs['repository']);
    }

    public function test_the_same_compose_id_in_two_instances_gives_two_resources(): void
    {
        $this->configure(['DOKPLOY_SERVER' => 'web-1']);
        $_SERVER['DOKPLOY_INSTANCES'] = 'default,other';
        $_SERVER['DOKPLOY_OTHER_URL'] = self::SECOND_URL;
        $_SERVER['DOKPLOY_OTHER_API_KEY'] = self::SECOND_API_KEY;
        $_SERVER['DOKPLOY_OTHER_SERVER'] = 'web-2';
        $first = Server::factory()->create(['name' => 'web-1']);
        $second = Server::factory()->create(['name' => 'web-2']);
        $this->fakeApi(other: $this->routes('other.example.com', projectName: 'Other', composeName: 'other-portal'));

        $this->assertSame(0, $this->collect());

        $one = Provider::where('key', 'dokploy')->firstOrFail();
        $two = Provider::where('key', 'dokploy-other')->firstOrFail();
        $this->assertSame(['dokploy', 'dokploy'], [$one->kind, $two->kind]);
        $this->assertSame(2, Provider::count());

        $this->assertSame(4, Resource::count());
        $this->assertSame(2, Resource::where('external_id', 'compose:cmp1')->count(), 'the same composeId, two rows');
        $this->assertSame('portal', $one->resources()->where('external_id', 'compose:cmp1')->firstOrFail()->name);
        $this->assertSame('other-portal', $two->resources()->where('external_id', 'compose:cmp1')->firstOrFail()->name);
        $this->assertSame($first->id, $one->resources()->where('external_id', 'compose:cmp1')->firstOrFail()->hosted_on_server_id);
        $this->assertSame($second->id, $two->resources()->where('external_id', 'compose:cmp1')->firstOrFail()->hosted_on_server_id);

        // Each instance asked its own host with its own key, and nothing else.
        foreach (Http::recorded() as [$request]) {
            $host = parse_url($request->url(), PHP_URL_HOST);
            $this->assertTrue($request->hasHeader('x-api-key', $host === 'other.example.com' ? self::SECOND_API_KEY : self::API_KEY));
        }
        $this->assertStringNotContainsString(self::SECOND_API_KEY, json_encode([DB::table('resources')->get(), DB::table('providers')->get()]));
    }

    public function test_an_instance_that_fails_does_not_stop_the_other_one(): void
    {
        $this->configure();
        $_SERVER['DOKPLOY_INSTANCES'] = 'default,other';
        $_SERVER['DOKPLOY_OTHER_URL'] = self::SECOND_URL;
        $_SERVER['DOKPLOY_OTHER_API_KEY'] = self::SECOND_API_KEY;
        $this->fakeApi(other: ['other.example.com/api/project.all' => self::answer(503, 'boom')]);

        $this->assertSame(1, $this->collect());

        $this->assertNotNull(Provider::where('key', 'dokploy')->firstOrFail()->last_collected_at);
        $this->assertNull(Provider::where('key', 'dokploy-other')->firstOrFail()->last_collected_at);
        $this->assertSame(2, Resource::count());
        $this->assertStringNotContainsString(self::SECOND_API_KEY, Artisan::output());
    }

    /** A raw answer, for the data providers: the Http facade does not exist yet when they run. */
    private static function answer(int $code, string $body, array $headers = []): GuzzleResponse
    {
        return new GuzzleResponse($code, ['Content-Type' => 'application/json', ...$headers], $body);
    }

    /**
     * Routes that replace the default answers of the first host, and what the pass must throw.
     *
     * @return array<string, array{array<string, mixed>, class-string<\Throwable>}>
     */
    public static function failures(): array
    {
        $project = fn (array $environments) => [['projectId' => 'prj1', 'name' => 'Shop', 'environments' => $environments]];
        $environment = fn (array $compose, array $applications) => ['environmentId' => 'env1', 'name' => 'production', 'compose' => $compose, 'applications' => $applications];
        $list = fn (array $payload) => ['dokploy.example.com/api/project.all' => $payload];
        $run = \RuntimeException::class;
        $http = RequestException::class;

        return [
            'project.all refused' => [['dokploy.example.com/api/project.all' => self::answer(401, '{"message":"Unauthorized"}')], $http],
            'project.all down' => [['dokploy.example.com/api/project.all' => self::answer(502, '<html>bad gateway</html>')], $http],
            'project.all not JSON' => [['dokploy.example.com/api/project.all' => self::answer(200, '<html>login</html>')], $run],
            'project.all moved' => [['dokploy.example.com/api/project.all' => self::answer(301, '', ['Location' => 'https://elsewhere.example.com/api/project.all'])], $run],
            'project.all is an object' => [$list(['projects' => []]), $run],
            'project without environments' => [$list([['projectId' => 'prj1', 'name' => 'Shop']]), $run],
            'environments is an object' => [$list([['projectId' => 'prj1', 'environments' => ['a' => 1]]]), $run],
            'project is not an object' => [$list(['Shop']), $run],
            'environment is not an object' => [$list($project(['production'])), $run],
            'environment without compose' => [$list($project([['environmentId' => 'env1', 'applications' => []]])), $run],
            'environment without applications' => [$list($project([['environmentId' => 'env1', 'compose' => []]])), $run],
            'compose without composeId' => [$list($project([$environment([['name' => 'portal']], [])])), $run],
            'compose id is not a string' => [$list($project([$environment([['composeId' => ['x']]], [])])), $run],
            'application without applicationId' => [$list($project([$environment([], [['name' => 'api']])])), $run],
            'application is not an object' => [$list($project([$environment([], ['app1'])])), $run],
            'compose.one down' => [['dokploy.example.com/api/compose.one?composeId=cmp1' => self::answer(500, '{"message":"boom"}')], $http],
            'application.one down' => [['dokploy.example.com/api/application.one?applicationId=app1' => self::answer(404, '{"message":"Not found"}')], $http],
            'compose.one not JSON' => [['dokploy.example.com/api/compose.one?composeId=cmp1' => self::answer(200, 'nope')], $run],
            'compose.one is a list' => [['dokploy.example.com/api/compose.one?composeId=cmp1' => [['composeId' => 'cmp1']]], $run],
            'compose.one is empty' => [['dokploy.example.com/api/compose.one?composeId=cmp1' => []], $run],
            'compose.one for another compose' => [['dokploy.example.com/api/compose.one?composeId=cmp1' => ['composeId' => 'cmp2', 'name' => 'x']], $run],
            'application.one for another application' => [['dokploy.example.com/api/application.one?applicationId=app1' => ['name' => 'x']], $run],
        ];
    }

    /**
     * @param  array<string, mixed>  $routes
     * @param  class-string<\Throwable>  $exception
     */
    #[DataProvider('failures')]
    public function test_an_error_or_an_answer_that_is_not_the_documented_shape_throws_instead_of_returning_a_partial_list(array $routes, string $exception): void
    {
        $this->fakeApi($routes);

        $this->expectException($exception);

        $this->discover();
    }

    public function test_a_url_that_is_not_http_fails_without_quoting_it(): void
    {
        $this->fakeApi();

        foreach (['ftp://user:canary-login@dokploy.example.com', 'dokploy.example.com', 'https://'] as $url) {
            try {
                $this->discover($url);
                $this->fail("{$url} was accepted.");
            } catch (\RuntimeException $error) {
                $this->assertStringNotContainsString('canary-login', $error->getMessage());
            }
        }
    }

    public function test_a_failed_pass_stores_nothing_and_does_not_quote_the_key(): void
    {
        $this->configure();
        $this->fakeApi(['dokploy.example.com/api/application.one?applicationId=app1' => self::answer(500, '{"message":"boom"}')]);

        $this->assertSame(1, $this->collect());

        $this->assertStringContainsString('collection failed, nothing was stored', Artisan::output());
        $this->assertStringNotContainsString(self::API_KEY, Artisan::output());
        $this->assertSame(0, Resource::count(), 'the compose read before the failure is not kept');
        $this->assertNull(Provider::firstOrFail()->last_collected_at);
    }

    public function test_an_instance_without_projects_is_an_empty_list(): void
    {
        $this->fakeApi(['dokploy.example.com/api/project.all' => []]);

        $this->assertSame([], $this->discover());
    }

    private function canary(string $field): string
    {
        return "canary-{$field}-secret";
    }

    /** @return list<DiscoveredResource> */
    private function discover(string $url = self::URL): array
    {
        $this->fakeApiIfNone();

        $instance = new InstanceConfig('dokploy', 'default', ['URL' => $url, 'API_KEY' => self::API_KEY, 'SERVER' => null], ['API_KEY']);

        return (new DokployIntegration)->collector($instance)->discover();
    }

    /** @param  array<string, string>  $extra */
    private function configure(array $extra = []): void
    {
        $_SERVER['DOKPLOY_URL'] = self::URL;
        $_SERVER['DOKPLOY_API_KEY'] = self::API_KEY;

        foreach ($extra as $name => $value) {
            $_SERVER[$name] = $value;
        }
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

    private bool $faked = false;

    private function fakeApiIfNone(): void
    {
        if (! $this->faked) {
            $this->fakeApi();
        }
    }

    /**
     * Serves the API from memory. A route is `host/path` (or `host/path?id` for a detail) and its
     * answer: a response is returned as it is, an array is a 200 JSON answer. `$routes` replaces
     * routes of the first host, `$other` is the whole table of the second one (empty by default).
     *
     * @param  array<string, mixed>  $routes
     * @param  array<string, mixed>  $other
     */
    private function fakeApi(array $routes = [], array $other = []): void
    {
        $this->faked = true;
        $table = [...$this->routes('dokploy.example.com'), ...$routes, ...$other];

        Http::fake(function (Request $request) use ($table) {
            $query = (string) parse_url($request->url(), PHP_URL_QUERY);
            $key = parse_url($request->url(), PHP_URL_HOST).parse_url($request->url(), PHP_URL_PATH).($query === '' ? '' : "?{$query}");

            $answer = $table[$key] ?? throw new \LogicException("Unexpected request to {$request->url()}");

            return $answer instanceof GuzzleResponse ? Create::promiseFor($answer) : Http::response($answer);
        });
    }

    /**
     * The answers of one host: one project with a compose (cmp1) and an application (app1).
     *
     * @return array<string, mixed>
     */
    private function routes(string $host, string $projectName = 'Shop', string $composeName = 'portal'): array
    {
        return [
            "{$host}/api/project.all" => [[
                'projectId' => 'prj1', 'name' => $projectName, 'description' => null,
                'environments' => [[
                    'environmentId' => 'env1', 'name' => 'production', 'isDefault' => true,
                    'compose' => [['composeId' => 'cmp1', 'name' => $composeName, 'composeStatus' => 'done']],
                    'applications' => [['applicationId' => 'app1', 'name' => 'api', 'applicationStatus' => 'running']],
                ]],
            ]],
            "{$host}/api/compose.one?composeId=cmp1" => $this->compose($composeName),
            "{$host}/api/application.one?applicationId=app1" => $this->application(),
        ];
    }

    /**
     * What a real compose answer carries next to the inventory: environment, compose file, keys, tokens.
     *
     * @return array<string, mixed>
     */
    private function compose(string $name): array
    {
        $c = $this->canary(...);

        return [
            'composeId' => 'cmp1', 'name' => $name, 'appName' => 'shop-portal-abc123', 'sourceType' => 'git', 'composeType' => 'docker-compose',
            'composeStatus' => 'done', 'autoDeploy' => true, 'createdAt' => '2026-01-02T03:04:05.000Z', 'environmentId' => 'env1',
            'customGitUrl' => sprintf('https://ci-bot:%s@git.example.com/team/portal.git?token=%s', $c('gitUrlLogin'), $c('gitUrlQuery')),
            'customGitBranch' => 'main', 'customGitSSHKeyId' => 'key-1', 'customGitSSHKey' => '-----BEGIN OPENSSH PRIVATE KEY-----'.$c('customGitSSHKey'),
            'env' => 'DB_PASSWORD='.$c('env'),
            'buildArgs' => 'TOKEN='.$c('buildArgs'),
            'buildSecrets' => 'NPM_TOKEN='.$c('buildSecrets'),
            'refreshToken' => $c('refreshToken'),
            'githubToken' => $c('githubToken'),
            'databasePassword' => $c('databasePassword'),
            'registryPassword' => $c('registryPassword'),
            'registry' => ['registryUrl' => 'registry.example.com', 'username' => 'ci', 'password' => $c('registryObject')],
            'composeFile' => "services:\n  web:\n    image: registry.example.com/portal:1.2\n"
                ."    labels:\n      - traefik.http.routers.portal.rule=Host(`portal.example.com`) || Host(`www.portal.example.com`)\n"
                ."    environment:\n      - DB_PASSWORD=".$c('composeFile')."\n"
                ."  db:\n    image: \"mariadb:11\"\n  private:\n    image: ci:".$c('imageLogin')."@registry.example.com/private:1\n",
            'domains' => [
                ['host' => 'portal.example.com', 'path' => '/', 'https' => true, 'port' => 80, 'certificateType' => 'letsencrypt'],
                ['host' => 'Extra.Example.com ', 'path' => '/', 'https' => true, 'port' => 80],
            ],
            'deployments' => [
                ['status' => 'error', 'createdAt' => '2026-03-01T10:00:00.000Z', 'logPath' => '/logs/'.$c('deploymentLog'), 'errorMessage' => 'failed with '.$c('deploymentError')],
                ['status' => 'done', 'createdAt' => '2026-03-02T10:00:00.000Z', 'logPath' => '/logs/'.$c('deploymentLog'), 'errorMessage' => null],
            ],
            'mounts' => [['type' => 'file', 'filePath' => '/app/.env', 'content' => $c('mountContent')]],
            'server' => ['serverId' => 's1', 'ipAddress' => '192.0.2.50', 'sshKey' => ['privateKey' => $c('serverSshKey')]],
            'environment' => ['environmentId' => 'env1', 'project' => ['projectId' => 'prj1', 'env' => $c('projectEnv')]],
        ];
    }

    /** @return array<string, mixed> */
    private function application(): array
    {
        return [
            'applicationId' => 'app1', 'name' => 'api', 'appName' => 'shop-api-def456', 'sourceType' => 'github',
            'applicationStatus' => 'running', 'autoDeploy' => false, 'createdAt' => '2026-02-01T00:00:00.000Z', 'environmentId' => 'env1',
            'githubRepository' => 'api', 'githubOwner' => 'acme', 'githubBranch' => 'release',
            'env' => 'API_KEY='.$this->canary('env'), 'buildArgs' => $this->canary('buildArgs'), 'refreshToken' => $this->canary('refreshToken'),
            'domains' => [], 'deployments' => [],
        ];
    }
}
