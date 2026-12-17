<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\RelationManagers\ResourcesRelationManager;
use App\Models\Client;
use App\Models\Resource;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ClientResourceTest extends TestCase
{
    use RefreshDatabase;

    private const DIMMED = 'opacity: 0.45';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    public function test_the_list_shows_the_clients_their_source_and_their_resources(): void
    {
        $manual = Client::factory()->create(['name' => 'Acme', 'email' => 'acme@example.com']);
        $synced = Client::factory()->create(['source' => 'crm', 'name' => 'Globex']);
        $manual->resources()->attach([Resource::factory()->create()->getKey(), Resource::factory()->create()->getKey()]);

        Livewire::test(ListClients::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$manual, $synced])
            ->assertSee('acme@example.com')
            ->assertTableColumnStateSet('source', 'crm', $synced)
            ->assertTableColumnStateSet('resources_count', 2, $manual);
    }

    public function test_an_inactive_client_is_dimmed_and_an_active_one_is_not(): void
    {
        $active = Client::factory()->create();

        Livewire::test(ListClients::class)->assertDontSee(self::DIMMED, false);

        $inactive = Client::factory()->create(['active' => false]);

        Livewire::test(ListClients::class)
            ->assertCanSeeTableRecords([$active, $inactive])
            ->assertSee(self::DIMMED, false);
    }

    public function test_the_filters_keep_the_clients_of_the_chosen_sources_and_the_inactive_ones(): void
    {
        $manual = Client::factory()->create();
        $crm = Client::factory()->create(['source' => 'crm']);
        $gone = Client::factory()->create(['source' => 'crm', 'active' => false]);

        Livewire::test(ListClients::class)
            ->filterTable('source', ['sources' => ['crm']])
            ->assertCanSeeTableRecords([$crm, $gone])
            ->assertCanNotSeeTableRecords([$manual])
            ->resetTableFilters()
            ->filterTable('source', ['sources' => ['manual']])
            ->assertCanSeeTableRecords([$manual])
            ->assertCanNotSeeTableRecords([$crm, $gone])
            ->resetTableFilters()
            ->filterTable('inactive')
            ->assertCanSeeTableRecords([$gone])
            ->assertCanNotSeeTableRecords([$manual, $crm]);
    }

    public function test_a_client_is_created_by_hand_without_asking_for_an_identifier(): void
    {
        Livewire::test(CreateClient::class)
            ->assertFormFieldDoesNotExist('external_id')
            ->assertFormFieldDoesNotExist('source')
            ->fillForm(['name' => 'Initech', 'email' => 'contact@example.com', 'city' => 'Springfield'])
            ->call('create')
            ->assertHasNoFormErrors();

        $client = Client::where('name', 'Initech')->firstOrFail();
        $this->assertSame('manual', $client->source);
        $this->assertTrue($client->active);
        $this->assertTrue($client->isManual());
        $this->assertMatchesRegularExpression('/\A[0-9A-HJKMNP-TV-Z]{26}\z/', $client->external_id);
    }

    public function test_two_clients_typed_by_hand_get_distinct_identifiers(): void
    {
        $first = Client::create(['name' => 'One']);
        $second = Client::create(['name' => 'Two']);

        $this->assertSame('manual', $first->source);
        $this->assertNotSame($first->external_id, $second->external_id);
    }

    public function test_the_name_is_required(): void
    {
        Livewire::test(CreateClient::class)
            ->fillForm(['name' => ''])
            ->call('create')
            ->assertHasFormErrors(['name' => 'required']);
    }

    public function test_a_manual_client_is_edited_and_deleted(): void
    {
        $client = Client::factory()->create(['name' => 'Before']);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->fillForm(['name' => 'After', 'active' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $client->refresh();
        $this->assertSame('After', $client->name);
        $this->assertFalse($client->active);

        Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->callAction(DeleteAction::class);

        $this->assertModelMissing($client);
    }

    public function test_a_synchronised_client_cannot_be_edited_nor_deleted(): void
    {
        $client = Client::factory()->create(['source' => 'crm', 'name' => 'Synced name', 'email' => 'synced@example.com']);

        $page = Livewire::test(EditClient::class, ['record' => $client->getKey()])
            ->assertOk()
            ->assertSee('crm')
            ->assertFormFieldIsDisabled('name')
            ->assertFormFieldIsDisabled('email')
            ->assertFormFieldIsDisabled('active')
            ->assertActionHidden(DeleteAction::class);

        // A form crafted by hand is not saved either: a disabled field is never dehydrated.
        $page->set('data.name', 'Hijacked')->call('save');

        $client->refresh();
        $this->assertSame('Synced name', $client->name);
        $this->assertTrue($client->active);
        $this->assertFalse(ClientResource::canDelete($client));
        $this->assertTrue(ClientResource::canDelete(Client::factory()->create()));
    }

    public function test_a_resource_is_attached_and_detached_even_on_a_synchronised_client(): void
    {
        $client = Client::factory()->create(['source' => 'crm']);
        $resource = Resource::factory()->create(['name' => 'vm-1.example.com']);
        $other = Resource::factory()->create();

        $manager = Livewire::test(ResourcesRelationManager::class, ['ownerRecord' => $client, 'pageClass' => EditClient::class])
            ->assertOk()
            ->assertCanNotSeeTableRecords([$resource]);

        $manager->callAction(TestAction::make('attach')->table(), ['recordId' => $resource->getKey()])
            ->assertHasNoFormErrors()
            ->assertCanSeeTableRecords([$resource])
            ->assertCanNotSeeTableRecords([$other]);

        $this->assertSame([$resource->getKey()], $client->resources()->pluck('resources.id')->all());

        $manager->callAction(TestAction::make('detach')->table($resource))
            ->assertCanNotSeeTableRecords([$resource]);

        $this->assertSame([], $client->resources()->pluck('resources.id')->all());
        $this->assertModelExists($resource);
    }

    public function test_the_global_search_finds_a_client_by_name(): void
    {
        $client = Client::factory()->create(['name' => 'Needle Industries']);
        Client::factory()->create(['name' => 'Haystack']);

        $this->assertSame(['name', 'email', 'city', 'registration_number'], ClientResource::getGloballySearchableAttributes());

        $urls = collect(Filament::getPanel('admin')->getGlobalSearchProvider()->getResults('Needle')->getCategories())
            ->flatten()
            ->map(fn ($result) => $result->url)
            ->all();
        $this->assertSame([ClientResource::getUrl('edit', ['record' => $client])], $urls);

        Livewire::test(ListClients::class)
            ->searchTable('Needle')
            ->assertCanSeeTableRecords([$client]);
    }

    public function test_the_labels_come_from_the_translations(): void
    {
        foreach (['en', 'fr', 'es'] as $locale) {
            app()->setLocale($locale);

            $this->assertSame(__('clients.navigation'), ClientResource::getNavigationLabel());
            $this->assertNotSame('clients.navigation', ClientResource::getNavigationLabel());
        }
    }
}
