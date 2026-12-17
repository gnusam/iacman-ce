<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Providers\Pages\EditProvider;
use App\Filament\Resources\Providers\Pages\ListProviders;
use App\Filament\Resources\Providers\ProviderResource;
use App\Models\Provider;
use App\Models\Resource;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class ProviderResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    public function test_the_list_shows_the_last_collection_and_the_count_of_active_resources(): void
    {
        Carbon::setTestNow('2026-03-10 12:00:00');
        $collected = Provider::factory()->collectedAt(now()->subHours(2))->create(['label' => 'Main cloud', 'key' => 'main-cloud']);
        $never = Provider::factory()->create(['label' => 'Fresh cloud']);
        Resource::factory()->count(2)->for($collected)->create();
        Resource::factory()->for($collected)->decommissioned()->create();

        Livewire::test(ListProviders::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$collected, $never])
            ->assertSee('Main cloud')
            ->assertSee('main-cloud')
            ->assertSee('2 hours ago')
            ->assertSee(__('providers.never_collected'))
            ->assertTableColumnStateSet('active_resources_count', 2, $collected)
            ->assertTableColumnStateSet('active_resources_count', 0, $never);
    }

    public function test_the_list_is_searchable_by_label_and_key(): void
    {
        $first = Provider::factory()->create(['label' => 'Alpha cloud', 'key' => 'alpha-key']);
        $second = Provider::factory()->create(['label' => 'Beta cloud', 'key' => 'beta-key']);

        Livewire::test(ListProviders::class)
            ->searchTable('beta-key')
            ->assertCanSeeTableRecords([$second])
            ->assertCanNotSeeTableRecords([$first]);
    }

    public function test_the_edit_page_saves_the_four_editable_fields(): void
    {
        $provider = Provider::factory()->create(['key' => 'kept-key', 'kind' => 'kept_kind']);

        Livewire::test(EditProvider::class, ['record' => $provider->getKey()])
            ->assertFormSet(['key' => 'kept-key', 'kind' => 'kept_kind'])
            ->fillForm(['label' => 'Renamed', 'account' => 'Team A', 'enabled' => false, 'billable' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $provider->refresh();
        $this->assertSame('Renamed', $provider->label);
        $this->assertSame('Team A', $provider->account);
        $this->assertFalse($provider->enabled);
        $this->assertFalse($provider->billable);
        $this->assertSame('kept-key', $provider->key);
        $this->assertSame('kept_kind', $provider->kind);
    }

    public function test_the_label_is_required(): void
    {
        $provider = Provider::factory()->create();

        Livewire::test(EditProvider::class, ['record' => $provider->getKey()])
            ->fillForm(['label' => ''])
            ->call('save')
            ->assertHasFormErrors(['label' => 'required']);
    }

    public function test_a_provider_is_neither_created_nor_deleted_from_the_screen(): void
    {
        $provider = Provider::factory()->create();

        $this->assertFalse(ProviderResource::canCreate());
        $this->assertFalse(ProviderResource::canDelete($provider));
        $this->assertFalse(ProviderResource::canDeleteAny());
        $this->assertSame(['index', 'edit'], array_keys(ProviderResource::getPages()));

        Livewire::test(ListProviders::class)->assertActionDoesNotExist(CreateAction::class);
        $this->get('/admin/providers/create')->assertNotFound();
    }

    public function test_no_value_of_the_environment_is_displayed(): void
    {
        $_SERVER['FAKECLOUD_TOKEN'] = 'canary-secret-value';

        try {
            $provider = Provider::factory()->create(['account' => 'FAKECLOUD', 'config' => ['instance' => 'default']]);

            Livewire::test(ListProviders::class)->assertDontSee('canary-secret-value');
            Livewire::test(EditProvider::class, ['record' => $provider->getKey()])->assertDontSee('canary-secret-value');
        } finally {
            unset($_SERVER['FAKECLOUD_TOKEN']);
        }
    }

    public function test_the_global_search_finds_a_provider_by_label_and_key(): void
    {
        $provider = Provider::factory()->create(['label' => 'Searchable cloud', 'key' => 'needle-key']);

        $this->assertSame(['label', 'key', 'account'], ProviderResource::getGloballySearchableAttributes());
        $this->assertSame('Searchable cloud', ProviderResource::getRecordTitle($provider));

        $results = Filament::getPanel('admin')->getGlobalSearchProvider()->getResults('needle-key');
        $this->assertSame(
            [ProviderResource::getUrl('edit', ['record' => $provider])],
            collect($results->getCategories())->flatten()->map(fn ($result) => $result->url)->all(),
        );
    }

    public function test_the_labels_come_from_the_translations(): void
    {
        foreach (['en', 'fr', 'es'] as $locale) {
            app()->setLocale($locale);

            $this->assertSame(__('providers.navigation'), ProviderResource::getNavigationLabel());
            $this->assertNotSame('providers.navigation', ProviderResource::getNavigationLabel());
        }
    }
}
