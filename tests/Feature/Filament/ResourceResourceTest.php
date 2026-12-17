<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Resources\CostState;
use App\Filament\Resources\Resources\Pages\EditResource;
use App\Filament\Resources\Resources\Pages\ListResources;
use App\Filament\Resources\Resources\Pages\ViewResource;
use App\Filament\Resources\Resources\ResourceResource;
use App\Filament\Resources\Resources\ResourceTypes;
use App\Models\Provider;
use App\Models\Resource;
use App\Models\Server;
use App\Models\User;
use App\Support\ProviderSync;
use Filament\Facades\Filament;
use IacMan\Data\DiscoveredResource;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Fixtures\FakeIntegration;
use Tests\TestCase;

class ResourceResourceTest extends TestCase
{
    use RefreshDatabase;

    private const DIMMED = 'opacity: 0.45';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        unset($_SERVER['FAKE_TOKEN']);

        parent::tearDown();
    }

    public function test_the_list_shows_the_type_the_provider_the_cost_and_the_last_sighting(): void
    {
        $provider = Provider::factory()->create(['label' => 'Main cloud']);
        $server = Resource::factory()->for($provider)->costing('12.5')->create(['type' => 'cloud_server', 'name' => 'web-1.example.com', 'last_seen_at' => now()->subDays(2)]);

        Livewire::test(ListResources::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$server])
            ->assertSee('Cloud server')
            ->assertSee('web-1.example.com')
            ->assertSee('Main cloud')
            ->assertSee('2 days ago')
            ->assertTableColumnStateSet('monthly_cost', '12.50 EUR', $server);
    }

    public function test_a_zero_cost_is_an_amount_and_a_missing_one_says_why(): void
    {
        $billing = Provider::factory()->create();
        $silent = Provider::factory()->create(['billable' => false]);

        $zero = Resource::factory()->for($billing)->costing('0')->create();
        $internal = Resource::factory()->for($billing)->create(['cost_exemption' => 'internal']);
        $notBilled = Resource::factory()->for($silent)->create();
        $unknown = Resource::factory()->for($billing)->create();

        Livewire::test(ListResources::class)
            ->assertTableColumnStateSet('monthly_cost', '0.00 EUR', $zero)
            ->assertTableColumnStateSet('monthly_cost', __('resources.cost.exemption.internal'), $internal)
            ->assertTableColumnStateSet('monthly_cost', __('resources.cost.not_billed'), $notBilled)
            ->assertTableColumnStateSet('monthly_cost', __('resources.cost.unknown'), $unknown);

        $this->assertSame(CostState::AMOUNT, CostState::of($zero));
        $this->assertSame(CostState::UNKNOWN, CostState::of($unknown));
    }

    public function test_a_decommissioned_resource_is_dimmed_and_an_active_one_is_not(): void
    {
        $active = Resource::factory()->create(['name' => 'alive.example.com']);

        Livewire::test(ListResources::class)->assertDontSee(self::DIMMED, false);

        $gone = Resource::factory()->decommissioned()->create(['name' => 'gone.example.com']);

        Livewire::test(ListResources::class)
            ->assertCanSeeTableRecords([$active, $gone])
            ->assertSee(self::DIMMED, false);
    }

    public function test_the_type_filter_keeps_the_chosen_types_and_offers_only_those_that_exist(): void
    {
        $volume = Resource::factory()->create(['type' => 'volume']);
        $domain = Resource::factory()->create(['type' => 'domain']);
        $server = Resource::factory()->create(['type' => 'cloud_server']);

        Livewire::test(ListResources::class)
            ->assertSee('Volume')
            ->assertDontSee('Certificate')
            ->filterTable('type', ['types' => ['volume', 'domain']])
            ->assertCanSeeTableRecords([$volume, $domain])
            ->assertCanNotSeeTableRecords([$server]);
    }

    public function test_the_provider_filter_keeps_the_chosen_providers(): void
    {
        $first = Provider::factory()->create();
        $second = Provider::factory()->create();
        $ofFirst = Resource::factory()->for($first)->create();
        $ofSecond = Resource::factory()->for($second)->create();

        Livewire::test(ListResources::class)
            ->filterTable('provider', ['providers' => [$second->getKey()]])
            ->assertCanSeeTableRecords([$ofSecond])
            ->assertCanNotSeeTableRecords([$ofFirst]);
    }

    public function test_the_unknown_cost_filter_keeps_what_has_neither_an_amount_nor_an_exemption(): void
    {
        $billing = Provider::factory()->create();
        $silent = Provider::factory()->create(['billable' => false]);

        $unknown = Resource::factory()->for($billing)->create();
        $priced = Resource::factory()->for($billing)->costing('3')->create();
        $exempt = Resource::factory()->for($billing)->create(['cost_exemption' => 'client']);
        $notBilled = Resource::factory()->for($silent)->create();

        Livewire::test(ListResources::class)
            ->filterTable('cost_unknown')
            ->assertCanSeeTableRecords([$unknown])
            ->assertCanNotSeeTableRecords([$priced, $exempt, $notBilled]);
    }

    public function test_the_decommissioned_filter_keeps_the_resources_the_provider_stopped_returning(): void
    {
        $active = Resource::factory()->create();
        $gone = Resource::factory()->decommissioned()->create();

        Livewire::test(ListResources::class)
            ->assertCanSeeTableRecords([$active, $gone])
            ->filterTable('decommissioned')
            ->assertCanSeeTableRecords([$gone])
            ->assertCanNotSeeTableRecords([$active]);
    }

    public function test_the_active_filter_leaves_out_the_decommissioned_resources(): void
    {
        $active = Resource::factory()->create();
        $gone = Resource::factory()->decommissioned()->create();

        Livewire::test(ListResources::class)
            ->filterTable('active')
            ->assertCanSeeTableRecords([$active])
            ->assertCanNotSeeTableRecords([$gone]);
    }

    public function test_the_table_is_searchable_by_name_identifier_and_ip(): void
    {
        $byName = Resource::factory()->create(['name' => 'needle-name.example.com', 'external_id' => 'a-1', 'ipv4' => '192.0.2.10']);
        $byId = Resource::factory()->create(['name' => 'other.example.com', 'external_id' => 'needle-id', 'ipv4' => '192.0.2.11']);
        $byIp = Resource::factory()->create(['name' => 'third.example.com', 'external_id' => 'c-3', 'ipv4' => '192.0.2.77']);

        Livewire::test(ListResources::class)
            ->searchTable('needle-name')
            ->assertCanSeeTableRecords([$byName])
            ->assertCanNotSeeTableRecords([$byId, $byIp])
            ->searchTable('needle-id')
            ->assertCanSeeTableRecords([$byId])
            ->searchTable('192.0.2.77')
            ->assertCanSeeTableRecords([$byIp])
            ->assertCanNotSeeTableRecords([$byName, $byId]);
    }

    public function test_the_global_search_finds_a_resource_by_name_identifier_and_ip(): void
    {
        $resource = Resource::factory()->create(['name' => 'findable.example.com', 'external_id' => 'ext-needle', 'ipv4' => '192.0.2.99', 'type' => 'vps']);
        $nameless = Resource::factory()->create(['name' => null, 'external_id' => 'bare-id']);

        $this->assertSame(['name', 'external_id', 'ipv4', 'ipv6'], ResourceResource::getGloballySearchableAttributes());
        $this->assertSame('bare-id', ResourceResource::getRecordTitle($nameless));

        $provider = Filament::getPanel('admin')->getGlobalSearchProvider();
        foreach (['findable', 'ext-needle', '192.0.2.99'] as $term) {
            $urls = collect($provider->getResults($term)->getCategories())->flatten()->map(fn ($result) => $result->url)->all();
            $this->assertSame([ResourceResource::getUrl('view', ['record' => $resource])], $urls, $term);
        }
    }

    public function test_the_view_page_shows_the_resource_and_the_servers_it_belongs_to(): void
    {
        $resource = Resource::factory()->costing('9', 'invoice')->create(['name' => 'db-1.example.com', 'region' => 'region-9']);
        $resource->servers()->attach(Server::factory()->create(['name' => 'srv-main']));

        Livewire::test(ViewResource::class, ['record' => $resource->getKey()])
            ->assertOk()
            ->assertSee('db-1.example.com')
            ->assertSee('region-9')
            ->assertSee('srv-main')
            ->assertSee('9.00 EUR')
            ->assertSee(__('resources.cost.source.invoice'));
    }

    public function test_raw_and_specs_are_shown_read_only_escaped_and_redacted(): void
    {
        $resource = Resource::factory()->create([
            'specs' => ['note' => '<b>bold</b>'],
            'raw' => ['note' => '<script>alert(1)</script>', 'password' => 'canary-secret-value', 'labels' => ['team' => 'infra']],
        ]);

        Livewire::test(ViewResource::class, ['record' => $resource->getKey()])
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)', false)
            ->assertDontSee('<b>bold</b>', false)
            ->assertSee('&lt;b&gt;bold&lt;/b&gt;', false)
            ->assertSee('infra')
            ->assertDontSee('canary-secret-value')
            ->assertDontSee('password');

        // Not editable through the form either.
        Livewire::test(EditResource::class, ['record' => $resource->getKey()])
            ->assertFormFieldDoesNotExist('raw')
            ->assertFormFieldDoesNotExist('name');
    }

    public function test_a_typed_cost_is_marked_manual_and_stamped(): void
    {
        $resource = Resource::factory()->create(['currency' => 'EUR']);

        Livewire::test(EditResource::class, ['record' => $resource->getKey()])
            ->fillForm(['monthly_cost' => '19.9', 'currency' => 'usd', 'cost_exemption' => 'none'])
            ->call('save')
            ->assertHasNoFormErrors();

        $resource->refresh();
        $this->assertSame('19.90', $resource->monthly_cost);
        $this->assertSame('USD', $resource->currency);
        $this->assertSame('manual', $resource->cost_source);
        $this->assertNotNull($resource->cost_observed_at);
        $this->assertNull($resource->cost_exemption);
    }

    public function test_the_exemption_alone_does_not_turn_a_reported_cost_into_a_manual_one(): void
    {
        $resource = Resource::factory()->costing('5', 'hetzner_api')->create();
        $observed = $resource->cost_observed_at;

        Livewire::test(EditResource::class, ['record' => $resource->getKey()])
            ->assertFormSet(['monthly_cost' => '5.00', 'cost_exemption' => 'none'])
            ->fillForm(['cost_exemption' => 'client'])
            ->call('save')
            ->assertHasNoFormErrors();

        $resource->refresh();
        $this->assertSame('client', $resource->cost_exemption);
        $this->assertSame('hetzner_api', $resource->cost_source);
        $this->assertTrue($observed->equalTo($resource->cost_observed_at));
    }

    public function test_clearing_the_amount_releases_the_manual_source(): void
    {
        $resource = Resource::factory()->costing('5')->create();

        Livewire::test(EditResource::class, ['record' => $resource->getKey()])
            ->fillForm(['monthly_cost' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $resource->refresh();
        $this->assertNull($resource->monthly_cost);
        $this->assertNull($resource->cost_source);
        $this->assertNull($resource->cost_observed_at);
    }

    public function test_the_form_refuses_a_negative_amount_and_a_bad_currency(): void
    {
        $resource = Resource::factory()->create();

        Livewire::test(EditResource::class, ['record' => $resource->getKey()])
            ->fillForm(['monthly_cost' => '-1', 'currency' => 'EURO'])
            ->call('save')
            ->assertHasFormErrors(['monthly_cost', 'currency']);
    }

    public function test_a_cost_typed_by_hand_survives_a_collection_without_prices(): void
    {
        $provider = Provider::factory()->create();
        $resource = Resource::factory()->for($provider)->create(['external_id' => 'vm-42', 'name' => 'vm-42.example.com']);

        Livewire::test(EditResource::class, ['record' => $resource->getKey()])
            ->fillForm(['monthly_cost' => '7.25'])
            ->call('save')
            ->assertHasNoFormErrors();

        app(ProviderSync::class)->refresh($provider, [
            new DiscoveredResource('vm-42', 'cloud_server', 'vm-42-renamed.example.com', status: 'running'),
        ]);

        $resource->refresh();
        $this->assertSame('vm-42-renamed.example.com', $resource->name);
        $this->assertSame('7.25', $resource->monthly_cost);
        $this->assertSame('manual', $resource->cost_source);
    }

    public function test_a_resource_is_neither_created_nor_deleted_from_the_screen(): void
    {
        $resource = Resource::factory()->create();

        $this->assertFalse(ResourceResource::canCreate());
        $this->assertFalse(ResourceResource::canDelete($resource));
        $this->assertFalse(ResourceResource::canDeleteAny());
        $this->assertSame(['index', 'view', 'edit'], array_keys(ResourceResource::getPages()));
    }

    public function test_the_type_labels_come_from_the_kernel_and_from_the_registry(): void
    {
        $this->assertSame('Cloud server', ResourceTypes::label('cloud_server'));
        $this->assertSame('some_unlisted_type', ResourceTypes::label('some_unlisted_type'));
        $this->assertSame('heroicon-o-cube', ResourceTypes::icon('some_unlisted_type'));

        foreach (['fr' => 'Serveur cloud', 'es' => 'Servidor en la nube'] as $locale => $label) {
            app()->setLocale($locale);
            $this->assertSame($label, ResourceTypes::label('cloud_server'));
        }
        app()->setLocale('en');

        $_SERVER['FAKE_TOKEN'] = 'a-value';
        $this->app->tag([FakeIntegration::class], IntegrationRegistry::TAG);
        $this->app->forgetInstance(IntegrationRegistry::class);

        $this->assertArrayHasKey('fake_thing', ResourceTypes::labels());
        $this->assertSame('fake.thing', ResourceTypes::label('fake_thing'));
        $this->assertSame('heroicon-o-cube', ResourceTypes::icon('fake_thing'));
        $this->assertSame('primary', ResourceTypes::color('fake_thing'));
        $this->assertSame('Cloud server', ResourceTypes::label('cloud_server'));
    }
}
