<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Gandi\GandiIntegration;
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

class GandiCollectorTest extends TestCase
{
    use RefreshDatabase;

    /** The token of the instance, and a secret the API would return: neither may reach the database. */
    private const TOKEN = 'canary-token-value';

    private const SECOND_TOKEN = 'canary-second-token';

    private const CANARY = 'canary-secret-value';

    private const VARIABLES = ['GANDI_TOKEN', 'GANDI_SHARING_ID', 'GANDI_INSTANCES', 'GANDI_2_TOKEN', 'GANDI_2_SHARING_ID'];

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

    public function test_without_its_variable_the_integration_is_inactive_and_with_it_active(): void
    {
        $this->assertContains('gandi', $this->keys($this->registry()->installed()));
        $this->assertNotContains('gandi', $this->keys($this->registry()->active()));

        $this->assertSame(0, $this->collect());
        $this->assertSame(0, Provider::count());

        $_SERVER['GANDI_SHARING_ID'] = 'org-1';
        $this->assertNotContains('gandi', $this->keys($this->registry()->active()), 'the sharing id alone is not an instance');

        $_SERVER['GANDI_TOKEN'] = self::TOKEN;
        $this->assertContains('gandi', $this->keys($this->registry()->active()));
    }

    public function test_the_provider_keeps_the_key_and_the_kind_of_the_first_collector(): void
    {
        $_SERVER['GANDI_TOKEN'] = self::TOKEN;
        $this->fakeApi();

        $this->collect();

        $provider = Provider::firstOrFail();
        $this->assertSame('gandi', $provider->key);
        $this->assertSame('gandi', $provider->kind);
        $this->assertTrue($provider->billable);
    }

    public function test_a_domain_is_named_after_its_fqdn_with_its_dates_and_its_renewal(): void
    {
        $this->fakeApi();

        $domain = $this->resource('example.com');

        $this->assertSame('domain', $domain->type);
        $this->assertSame('example.com', $domain->name);
        $this->assertSame('clientTransferProhibited,serverTransferProhibited', $domain->status);
        $this->assertSame('gandi', $domain->region);
        $this->assertNull($domain->ipv4);
        $this->assertNull($domain->monthlyCost);
        $this->assertNull($domain->currency, 'no price, so no currency is claimed');
        $this->assertSame(
            ['registrar' => 'gandi', 'expiration' => '2027-05-05T10:00:00Z', 'creation' => '2020-05-05T10:00:00Z', 'autorenew' => 'auto'],
            $domain->specs,
        );

        $this->assertSame('manual', $this->resource('example.net')->specs['autorenew']);
    }

    public function test_the_renewal_is_read_from_a_boolean_or_from_an_object(): void
    {
        $this->fakeApi(['/v5/domain/domains' => [
            $this->domain(['fqdn' => 'bool-on.example.com', 'autorenew' => true]),
            $this->domain(['fqdn' => 'bool-off.example.com', 'autorenew' => false]),
            $this->domain(['fqdn' => 'object-on.example.com', 'autorenew' => ['enabled' => true]]),
            $this->domain(['fqdn' => 'object-off.example.com', 'autorenew' => ['enabled' => false]]),
            $this->domain(['fqdn' => 'none.example.com', 'autorenew' => null]),
        ]]);

        $this->assertSame('auto', $this->resource('bool-on.example.com')->specs['autorenew']);
        $this->assertSame('manual', $this->resource('bool-off.example.com')->specs['autorenew']);
        $this->assertSame('auto', $this->resource('object-on.example.com')->specs['autorenew']);
        $this->assertSame('manual', $this->resource('object-off.example.com')->specs['autorenew']);
        $this->assertSame('manual', $this->resource('none.example.com')->specs['autorenew']);
    }

    public function test_a_certificate_is_keyed_by_its_common_name_and_the_latest_one_wins(): void
    {
        $this->fakeApi();

        $certificate = $this->resource('cert:www.example.com');

        $this->assertSame('certificate', $certificate->type);
        $this->assertSame('www.example.com', $certificate->name);
        $this->assertSame('valid', $certificate->status);
        $this->assertSame('gandi', $certificate->region);
        $this->assertNull($certificate->monthlyCost);
        $this->assertSame([
            'cn' => 'www.example.com', 'gandi_id' => 'cert-new', 'package' => 'Single name',
            'expiration' => '2027-03-01T00:00:00Z', 'alt_names' => ['www.example.com', 'example.com'],
        ], $certificate->specs);

        $ids = array_map(fn (DiscoveredResource $r) => $r->externalId, $this->discover());
        $this->assertSame(1, count(array_keys($ids, 'cert:www.example.com')), 'the renewed certificate does not leave a second row');
    }

    public function test_a_certificate_package_falls_back_to_the_type_label_then_to_a_plain_string(): void
    {
        $this->fakeApi(['/v5/certificate/issued-certs' => [
            $this->certificate(['id' => 'cert-a', 'cn' => 'a.example.com', 'package' => ['type_label' => 'Basic']]),
            $this->certificate(['id' => 'cert-b', 'cn' => 'b.example.com', 'package' => 'legacy']),
        ]]);

        $this->assertSame('Basic', $this->resource('cert:a.example.com')->specs['package']);
        $this->assertSame('legacy', $this->resource('cert:b.example.com')->specs['package']);
    }

    public function test_every_list_is_read_to_its_last_page_with_the_token_in_a_header_and_the_sharing_id_in_the_query(): void
    {
        $_SERVER['GANDI_SHARING_ID'] = 'org-1';
        $domains = array_map(fn (int $number) => $this->domain(['fqdn' => "d{$number}.example.com"]), range(1, 101));
        $this->fakeApi(['/v5/domain/domains' => $domains]);

        $found = array_filter($this->discover(['SHARING_ID' => 'org-1']), fn (DiscoveredResource $r) => $r->type === 'domain');

        $this->assertCount(101, $found);
        Http::assertSent(fn (Request $request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/domain/domains') && (int) $request['page'] === 2 && $request['sharing_id'] === 'org-1');
        Http::assertSent(fn (Request $request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/issued-certs') && $request['sharing_id'] === 'org-1');
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.self::TOKEN));
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('api.gandi.net', parse_url($request->url(), PHP_URL_HOST));
            $this->assertStringNotContainsString(self::TOKEN, $request->url());
        }
    }

    public function test_without_a_sharing_id_none_is_sent(): void
    {
        $this->fakeApi();

        $this->discover();

        foreach (Http::recorded() as [$request]) {
            $this->assertArrayNotHasKey('sharing_id', $request->data());
        }
    }

    public function test_an_empty_organization_is_an_empty_list(): void
    {
        $this->fakeApi(['/v5/domain/domains' => [], '/v5/certificate/issued-certs' => []]);

        $this->assertSame([], $this->discover());
    }

    /** A raw answer, for the data providers: the Http facade does not exist yet when they run. */
    private static function answer(int $code, string $body, array $headers = []): GuzzleResponse
    {
        return new GuzzleResponse($code, ['Content-Type' => 'application/json', ...$headers], $body);
    }

    /** @return array<string, array{array<string, mixed>, class-string<\Throwable>}> */
    public static function failures(): array
    {
        $domain = '{"fqdn":"a.example.com"}';
        $fullPage = '['.implode(',', array_map(fn (int $number) => '{"fqdn":"d'.$number.'.example.com"}', range(1, 100))).']';
        $counted = fn (string $body, string $count) => self::answer(200, $body, ['Total-Count' => $count]);

        return [
            'bad token on the domains' => [['/v5/domain/domains' => self::answer(401, '{"message":"unauthorized"}')], RequestException::class],
            'server error on the domains' => [['/v5/domain/domains' => self::answer(500, 'boom')], RequestException::class],
            'certificate scope not granted' => [['/v5/certificate/issued-certs' => self::answer(403, '{"message":"forbidden"}')], RequestException::class],
            'rate limited on the certificates' => [['/v5/certificate/issued-certs' => self::answer(429, '{"message":"slow down"}')], RequestException::class],
            'error on the second page' => [['/v5/domain/domains' => [$counted($fullPage, '101'), self::answer(502, 'boom')]], RequestException::class],
            'answer that is not JSON' => [['/v5/domain/domains' => $counted('<html>maintenance</html>', '1')], \RuntimeException::class],
            'answer that is an object' => [['/v5/domain/domains' => $counted('{"fqdn":"a.example.com"}', '1')], \RuntimeException::class],
            'item without a fqdn' => [['/v5/domain/domains' => $counted('[{"id":"x"}]', '1')], \RuntimeException::class],
            'certificate without a common name' => [['/v5/certificate/issued-certs' => $counted('[{"id":"x"}]', '1')], \RuntimeException::class],
            'certificate without an id' => [['/v5/certificate/issued-certs' => $counted('[{"cn":"a.example.com"}]', '1')], \RuntimeException::class],
            'the same domain twice in a list' => [['/v5/domain/domains' => $counted("[{$domain},{$domain}]", '2')], \RuntimeException::class],
            'pagination that ignores the page' => [['/v5/domain/domains' => $counted($fullPage, '100')], \RuntimeException::class],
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

    public function test_a_failed_pass_stores_nothing_and_does_not_quote_the_token(): void
    {
        $_SERVER['GANDI_TOKEN'] = self::TOKEN;
        $this->fakeApi(['/v5/certificate/issued-certs' => self::answer(403, '{"message":"forbidden"}')]);

        $status = $this->collect();

        $this->assertSame(1, $status);
        $this->assertStringContainsString('collection failed, nothing was stored', Artisan::output());
        $this->assertStringNotContainsString(self::TOKEN, Artisan::output());
        $this->assertSame(0, Resource::count(), 'the domains read before the failure are not kept');
        $this->assertNull(Provider::firstOrFail()->last_collected_at);
    }

    public function test_two_organizations_are_two_providers_and_the_same_domain_in_both_does_not_collide(): void
    {
        $_SERVER['GANDI_INSTANCES'] = 'default,2';
        $_SERVER['GANDI_TOKEN'] = self::TOKEN;
        $_SERVER['GANDI_2_TOKEN'] = self::SECOND_TOKEN;
        $_SERVER['GANDI_2_SHARING_ID'] = 'org-2';
        $this->fakeApi(second: [
            '/v5/domain/domains' => [$this->domain(['fqdn' => 'example.com', 'status' => ['serverHold']])],
            '/v5/certificate/issued-certs' => [],
        ]);

        $this->assertSame(0, $this->collect());

        $first = Provider::where('key', 'gandi')->firstOrFail();
        $second = Provider::where('key', 'gandi-2')->firstOrFail();
        $this->assertSame(['gandi', 'gandi'], [$first->kind, $second->kind]);
        $this->assertSame(2, Provider::count());

        $this->assertSame(4, $first->resources()->count());
        $this->assertSame(1, $second->resources()->count());
        $this->assertSame('clientTransferProhibited,serverTransferProhibited', $first->resources()->where('external_id', 'example.com')->firstOrFail()->status);
        $this->assertSame('serverHold', $second->resources()->where('external_id', 'example.com')->firstOrFail()->status);

        // Each instance asked with its own token, and only the second one with its organization.
        foreach (Http::recorded() as [$request]) {
            $second = $request->hasHeader('Authorization', 'Bearer '.self::SECOND_TOKEN);
            $this->assertTrue($second || $request->hasHeader('Authorization', 'Bearer '.self::TOKEN));
            $this->assertSame($second ? 'org-2' : null, $request->data()['sharing_id'] ?? null);
        }
        $this->assertStringNotContainsString(self::SECOND_TOKEN, json_encode([DB::table('resources')->get(), DB::table('providers')->get()]));
    }

    public function test_an_organization_that_fails_does_not_stop_the_other_one(): void
    {
        $_SERVER['GANDI_INSTANCES'] = 'default,2';
        $_SERVER['GANDI_TOKEN'] = self::TOKEN;
        $_SERVER['GANDI_2_TOKEN'] = self::SECOND_TOKEN;
        $this->fakeApi(second: ['/v5/domain/domains' => self::answer(401, '{"message":"unauthorized"}')]);

        $this->assertSame(1, $this->collect());

        $this->assertNotNull(Provider::where('key', 'gandi')->firstOrFail()->last_collected_at);
        $this->assertNull(Provider::where('key', 'gandi-2')->firstOrFail()->last_collected_at);
        $this->assertStringNotContainsString(self::SECOND_TOKEN, Artisan::output());
    }

    public function test_no_secret_of_the_answer_reaches_the_database(): void
    {
        $_SERVER['GANDI_TOKEN'] = self::TOKEN;
        $this->fakeApi();

        $status = $this->collect();

        $this->assertSame(0, $status);
        $this->assertSame(4, Resource::count());

        $stored = json_encode([DB::table('resources')->get(), DB::table('providers')->get(), DB::table('servers')->get()]);
        $this->assertStringNotContainsString(self::CANARY, $stored);
        $this->assertStringNotContainsString(self::TOKEN, $stored);
        $this->assertStringNotContainsString(self::CANARY, Artisan::output());

        // The whitelist keeps the inventory data...
        $raw = Resource::where('external_id', 'example.com')->firstOrFail()->raw;
        $this->assertSame('dom-1', $raw['id']);
        $this->assertSame('example.com', $raw['fqdn']);
        $this->assertSame(['clientTransferProhibited', 'serverTransferProhibited'], $raw['status']);
        $this->assertSame('2027-05-05T10:00:00Z', $raw['dates']['registry_ends_at']);

        $cert = Resource::where('external_id', 'cert:www.example.com')->firstOrFail()->raw;
        $this->assertSame('cert-new', $cert['id']);
        $this->assertSame('Single name', $cert['package']['name_label']);

        // ... and leaves out what was never asked for, whatever its name.
        foreach (['owner', 'domain_owner', 'orga_owner', 'api_key', 'auth_code', 'authinfo', 'contact'] as $field) {
            $this->assertArrayNotHasKey($field, $raw);
        }
        foreach (['cert', 'csr', 'intermediate', 'contact', 'dcv_token', 'private_key'] as $field) {
            $this->assertArrayNotHasKey($field, $cert);
        }
        $this->assertArrayNotHasKey('href', $cert['package']);

        // A whitelisted field that carries a secret goes through the redactor, the second filter.
        $tags = Resource::where('external_id', 'example.net')->firstOrFail()->raw['tags'];
        $this->assertSame('blue', $tags['team']);
        $this->assertStringNotContainsString(self::CANARY, json_encode($tags));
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
     * @param  array<string, string>  $values  what the environment gives besides the token
     * @return list<DiscoveredResource>
     */
    private function discover(array $values = []): array
    {
        $instance = new InstanceConfig('gandi', 'default', ['TOKEN' => self::TOKEN, ...$values], ['TOKEN']);

        return (new GandiIntegration)->collector($instance)->discover();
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
     * Serves the API from memory, paginated as the real one: a route is a path and its items (a
     * response is returned as it is, a list of responses is served one per page). The pages
     * are cut by the `page` and `per_page` parameters and counted in the Total-Count header. The
     * second instance (token `SECOND_TOKEN`) has its own routes, empty by default.
     *
     * @param  array<string, mixed>  $routes
     * @param  array<string, mixed>|null  $second
     */
    private function fakeApi(array $routes = [], ?array $second = null): void
    {
        $routes = [
            '/v5/domain/domains' => [$this->domain(), $this->domain(['fqdn' => 'example.net', 'autorenew' => false, 'tags' => ['team' => 'blue', 'db_password' => self::CANARY]]), $this->domain(['fqdn' => 'example.org'])],
            '/v5/certificate/issued-certs' => [
                $this->certificate(['id' => 'cert-old', 'dates' => ['ends_at' => '2026-03-01T00:00:00Z']]),
                $this->certificate(),
            ],
            ...$routes,
        ];

        Http::fake(function (Request $request) use ($routes, $second) {
            $secondOnly = $request->hasHeader('Authorization', 'Bearer '.self::SECOND_TOKEN);
            $table = $secondOnly ? ($second ?? []) : $routes;
            $path = parse_url($request->url(), PHP_URL_PATH);
            $answer = $table[$path] ?? throw new \LogicException("Unexpected request to {$request->url()}");

            if ($answer instanceof GuzzleResponse) {
                return Create::promiseFor($answer);
            }

            // A list of responses is one per page; a list of items is cut here.
            if ($answer !== [] && $answer[0] instanceof GuzzleResponse) {
                return Create::promiseFor($answer[(int) $request['page'] - 1] ?? throw new \LogicException("No page for {$request->url()}"));
            }

            return Http::response(array_slice($answer, ((int) $request['page'] - 1) * (int) $request['per_page'], (int) $request['per_page']), 200, ['Total-Count' => (string) count($answer)]);
        });
    }

    /**
     * What a real answer carries next to the inventory: the owner contacts, the auth code.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function domain(array $overrides = []): array
    {
        return [
            'id' => 'dom-1', 'fqdn' => 'example.com', 'tld' => 'com', 'status' => ['clientTransferProhibited', 'serverTransferProhibited'],
            'autorenew' => true, 'sharing_id' => 'org-1', 'tags' => [],
            'dates' => ['created_at' => '2020-05-05T10:00:00Z', 'registry_created_at' => '2020-05-05T10:00:00Z', 'registry_ends_at' => '2027-05-05T10:00:00Z', 'updated_at' => '2026-01-01T00:00:00Z'],
            'nameserver' => ['current' => 'livedns'],
            'owner' => 'Ada Lovelace', 'domain_owner' => 'Ada Lovelace', 'orga_owner' => 'org-1',
            'api_key' => self::CANARY, 'auth_code' => self::CANARY, 'authinfo' => self::CANARY,
            'contact' => ['email' => 'owner@example.com', 'password' => self::CANARY],
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function certificate(array $overrides = []): array
    {
        return [
            'id' => 'cert-new', 'cn' => 'www.example.com', 'altnames' => ['www.example.com', 'example.com'], 'status' => 'valid',
            'package' => ['name' => 'cert_std_1_0_0', 'name_label' => 'Single name', 'type_label' => 'Basic', 'wildcard' => false, 'max_domains' => 1, 'href' => 'https://api.example.com/p'],
            'dates' => ['created_at' => '2026-03-01T00:00:00Z', 'started_at' => '2026-03-01T00:00:00Z', 'ends_at' => '2027-03-01T00:00:00Z'],
            'cert' => '-----BEGIN CERTIFICATE-----'.self::CANARY, 'csr' => '-----BEGIN CERTIFICATE REQUEST-----'.self::CANARY,
            'intermediate' => self::CANARY, 'contact' => ['email' => 'owner@example.com'], 'dcv_token' => self::CANARY, 'private_key' => self::CANARY,
            ...$overrides,
        ];
    }
}
