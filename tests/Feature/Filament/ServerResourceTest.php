<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Servers\Pages\CreateServer;
use App\Filament\Resources\Servers\Pages\EditServer;
use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\RelationManagers\HostedResourcesRelationManager;
use App\Filament\Resources\Servers\RelationManagers\ResourcesRelationManager;
use App\Filament\Resources\Servers\ServerCost;
use App\Filament\Resources\Servers\ServerResource;
use App\Models\Resource;
use App\Models\Server;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ServerResourceTest extends TestCase
{
    use RefreshDatabase;

    private const DIMMED = 'opacity: 0.45';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    public function test_the_list_shows_the_servers_with_their_cycle_and_their_active_resources(): void
    {
        $server = Server::factory()->create(['name' => 'srv-main', 'hostname' => 'main.example.com', 'os' => 'Debian']);
        $server->resources()->attach([
            Resource::factory()->create()->getKey(),
            Resource::factory()->create()->getKey(),
            Resource::factory()->decommissioned()->create()->getKey(),
        ]);

        Livewire::test(ListServers::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$server])
            ->assertSee('srv-main')
            ->assertSee('main.example.com')
            ->assertSee('Active')
            ->assertTableColumnStateSet('active_resources_count', 2, $server);
    }

    public function test_a_server_is_created_from_the_form(): void
    {
        Livewire::test(CreateServer::class)
            ->fillForm([
                'name' => 'srv-new',
                'hostname' => 'new.example.com',
                'os' => 'Debian',
                'reverse_dns' => 'new.example.com',
                'service_type' => 'web',
                'ports_services' => '22 ssh, 443 https',
                'lifecycle' => 'to_decommission',
                'decommission_at' => '2026-06-30',
                'notes' => 'Replaced by srv-next.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $server = Server::where('name', 'srv-new')->firstOrFail();
        $this->assertSame('to_decommission', $server->lifecycle);
        $this->assertSame('2026-06-30', $server->decommission_at->toDateString());
        $this->assertSame('22 ssh, 443 https', $server->ports_services);
    }

    public function test_a_new_server_is_active_unless_said_otherwise(): void
    {
        Livewire::test(CreateServer::class)
            ->assertFormSet(['lifecycle' => 'active'])
            ->fillForm(['name' => 'srv-plain'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('active', Server::where('name', 'srv-plain')->value('lifecycle'));
    }

    public function test_the_name_is_required_and_unique(): void
    {
        $existing = Server::factory()->create(['name' => 'taken']);
        $other = Server::factory()->create(['name' => 'free']);

        Livewire::test(CreateServer::class)
            ->fillForm(['name' => ''])
            ->call('create')
            ->assertHasFormErrors(['name' => 'required']);

        Livewire::test(CreateServer::class)
            ->fillForm(['name' => 'taken'])
            ->call('create')
            ->assertHasFormErrors(['name' => 'unique']);

        // Saving a server under its own name is not a duplicate.
        Livewire::test(EditServer::class, ['record' => $existing->getKey()])
            ->fillForm(['hostname' => 'taken.example.com'])
            ->call('save')
            ->assertHasNoFormErrors();

        Livewire::test(EditServer::class, ['record' => $other->getKey()])
            ->fillForm(['name' => 'taken'])
            ->call('save')
            ->assertHasFormErrors(['name' => 'unique']);
    }

    public function test_a_server_is_edited_and_deleted(): void
    {
        $server = Server::factory()->create(['name' => 'srv-old']);

        Livewire::test(EditServer::class, ['record' => $server->getKey()])
            ->fillForm(['name' => 'srv-renamed', 'os' => 'Alpine', 'lifecycle' => 'archived'])
            ->call('save')
            ->assertHasNoFormErrors();

        $server->refresh();
        $this->assertSame('srv-renamed', $server->name);
        $this->assertSame('Alpine', $server->os);
        $this->assertSame('archived', $server->lifecycle);

        Livewire::test(EditServer::class, ['record' => $server->getKey()])
            ->callAction('delete');

        $this->assertModelMissing($server);
    }

    public function test_an_archived_server_is_dimmed_and_the_lifecycle_filter_offers_chips(): void
    {
        $live = Server::factory()->create();
        $archived = Server::factory()->create(['lifecycle' => 'archived']);

        Livewire::test(ListServers::class)
            ->assertCanSeeTableRecords([$live, $archived])
            ->assertSee(self::DIMMED, false)
            ->filterTable('lifecycle', ['lifecycles' => ['archived']])
            ->assertCanSeeTableRecords([$archived])
            ->assertCanNotSeeTableRecords([$live]);

        $archived->delete();
        Livewire::test(ListServers::class)->assertDontSee(self::DIMMED, false);
    }

    public function test_the_list_is_searchable_by_name_hostname_and_reverse_dns(): void
    {
        $byName = Server::factory()->create(['name' => 'needle-name']);
        $byHost = Server::factory()->create(['hostname' => 'needle-host.example.com']);
        $byRdns = Server::factory()->create(['reverse_dns' => 'needle-rdns.example.com']);
        $none = Server::factory()->create();

        Livewire::test(ListServers::class)
            ->searchTable('needle')
            ->assertCanSeeTableRecords([$byName, $byHost, $byRdns])
            ->assertCanNotSeeTableRecords([$none]);

        $urls = collect(Filament::getPanel('admin')->getGlobalSearchProvider()->getResults('needle-rdns')->getCategories())
            ->flatten()
            ->map(fn ($result) => $result->url)
            ->all();
        $this->assertSame([ServerResource::getUrl('edit', ['record' => $byRdns])], $urls);
    }

    public function test_a_resource_is_attached_and_detached(): void
    {
        $server = Server::factory()->create();
        $resource = Resource::factory()->create(['name' => 'vm-1.example.com']);
        $other = Resource::factory()->create();

        $manager = Livewire::test(ResourcesRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
            ->assertOk()
            ->assertCanNotSeeTableRecords([$resource]);

        $manager->callAction(TestAction::make('attach')->table(), ['recordId' => $resource->getKey()])
            ->assertHasNoFormErrors()
            ->assertCanSeeTableRecords([$resource])
            ->assertCanNotSeeTableRecords([$other]);

        $this->assertSame([$resource->getKey()], $server->resources()->pluck('resources.id')->all());

        $manager->callAction(TestAction::make('detach')->table($resource))
            ->assertCanNotSeeTableRecords([$resource]);

        $this->assertSame([], $server->resources()->pluck('resources.id')->all());
        $this->assertModelExists($resource);
    }

    public function test_the_monthly_cost_is_the_sum_of_the_active_resources_per_currency(): void
    {
        $server = Server::factory()->create();
        $server->resources()->attach([
            Resource::factory()->costing('10.10')->create(['currency' => 'EUR'])->getKey(),
            Resource::factory()->costing('5.20')->create(['currency' => 'EUR'])->getKey(),
            Resource::factory()->costing('3.00')->create(['currency' => 'USD'])->getKey(),
            // Neither a decommissioned resource nor one without a cost counts.
            Resource::factory()->costing('100')->decommissioned()->create(['currency' => 'EUR'])->getKey(),
            Resource::factory()->create(['currency' => 'EUR'])->getKey(),
        ]);

        $this->assertSame(['EUR' => 1530, 'USD' => 300], ServerCost::totals($server->load('resources')));
        $this->assertSame('15.30 EUR, 3.00 USD', ServerCost::text($server));

        Livewire::test(ListServers::class)
            ->assertTableColumnStateSet('cost', '15.30 EUR, 3.00 USD', $server);

        Livewire::test(EditServer::class, ['record' => $server->getKey()])
            ->assertSee('15.30 EUR, 3.00 USD');

        Livewire::test(ResourcesRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
            ->assertSee('15.30 EUR, 3.00 USD');
    }

    public function test_a_server_without_a_priced_resource_says_so_instead_of_showing_zero(): void
    {
        $server = Server::factory()->create();
        $server->resources()->attach(Resource::factory()->create()->getKey());

        $this->assertNull(ServerCost::text($server->load('resources')));

        Livewire::test(ListServers::class)
            ->assertTableColumnStateSet('cost', __('servers.cost.none'), $server);
    }

    public function test_the_hosted_applications_are_listed_and_read_only(): void
    {
        $server = Server::factory()->create();
        $app = Resource::factory()->create(['type' => 'hosted_app', 'name' => 'site-1.example.com', 'hosted_on_server_id' => $server->getKey()]);
        $elsewhere = Resource::factory()->create(['type' => 'hosted_app']);

        Livewire::test(HostedResourcesRelationManager::class, ['ownerRecord' => $server, 'pageClass' => EditServer::class])
            ->assertCanSeeTableRecords([$app])
            ->assertCanNotSeeTableRecords([$elsewhere])
            ->assertSee('site-1.example.com')
            ->assertActionDoesNotExist(TestAction::make('attach')->table())
            ->assertActionDoesNotExist(TestAction::make('detach')->table($app));
    }

    public function test_the_labels_come_from_the_translations(): void
    {
        foreach (['en', 'fr', 'es'] as $locale) {
            app()->setLocale($locale);

            $this->assertSame(__('servers.navigation'), ServerResource::getNavigationLabel());
            $this->assertNotSame('servers.navigation', ServerResource::getNavigationLabel());
        }
    }
}
