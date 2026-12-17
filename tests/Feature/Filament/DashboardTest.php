<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Resources\CostState;
use App\Filament\Resources\Resources\Pages\ListResources;
use App\Filament\Resources\Resources\ResourceResource;
use App\Filament\Widgets\CostByProvider;
use App\Filament\Widgets\CostOverview;
use App\Models\Provider;
use App\Models\Resource;
use App\Models\User;
use App\Support\CostFigures;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private Provider $cloud;

    private Provider $silent;

    /** @var array<string, resource> */
    private array $r = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    /**
     * Two currencies, two providers, and a decommissioned resource, counted by hand:
     *
     *   cloud  : 10.10 EUR + 5.20 EUR + 3.00 USD, one unknown, one exempt  -> 5 active
     *   silent : 1.70 EUR, one resource of a provider that does not bill   -> 2 active
     *   a 100.00 EUR resource that was decommissioned counts for nothing but "not seen again".
     */
    private function seedInventory(): void
    {
        $this->cloud = Provider::factory()->create(['label' => 'Cloud']);
        $this->silent = Provider::factory()->create(['label' => 'Silent', 'billable' => false]);

        $this->r['a'] = Resource::factory()->for($this->cloud)->costing('10.10')->create(['currency' => 'EUR']);
        $this->r['b'] = Resource::factory()->for($this->cloud)->costing('5.20')->create(['currency' => 'EUR']);
        $this->r['c'] = Resource::factory()->for($this->cloud)->costing('3.00')->create(['currency' => 'USD']);
        $this->r['unknown'] = Resource::factory()->for($this->cloud)->create();
        $this->r['exempt'] = Resource::factory()->for($this->cloud)->create(['cost_exemption' => 'internal']);
        $this->r['unpriced'] = Resource::factory()->for($this->silent)->create();
        $this->r['small'] = Resource::factory()->for($this->silent)->costing('1.70')->create(['currency' => 'EUR']);
        $this->r['gone'] = Resource::factory()->for($this->cloud)->costing('100')->decommissioned()->create(['currency' => 'EUR']);
        $this->r['gone_unknown'] = Resource::factory()->for($this->cloud)->decommissioned()->create();
    }

    public function test_the_figures_match_a_count_by_hand(): void
    {
        $this->seedInventory();

        $figures = CostFigures::get();

        $this->assertSame(['EUR' => '17.00', 'USD' => '3.00'], $figures['totals']);
        $this->assertSame(7, $figures['active']);
        $this->assertSame(1, $figures['unknown']);
        $this->assertSame(2, $figures['not_seen']);
        $this->assertSame(
            [
                ['id' => $this->cloud->id, 'label' => 'Cloud', 'billable' => true, 'active' => 5, 'unknown' => 1, 'totals' => ['EUR' => '15.30', 'USD' => '3.00']],
                ['id' => $this->silent->id, 'label' => 'Silent', 'billable' => false, 'active' => 2, 'unknown' => 0, 'totals' => ['EUR' => '1.70']],
            ],
            $figures['providers'],
        );
    }

    public function test_the_unknown_count_is_the_one_of_the_resources_list(): void
    {
        $this->seedInventory();

        $this->assertSame(
            CostState::unknown(Resource::query()->whereNull('decommissioned_at'))->count(),
            CostFigures::get()['unknown'],
        );
    }

    public function test_the_cards_show_each_currency_apart_and_the_counts(): void
    {
        $this->seedInventory();

        Livewire::test(CostOverview::class)
            ->assertSee('Monthly cost (EUR)')
            ->assertSee('17.00 EUR')
            ->assertSee('Monthly cost (USD)')
            ->assertSee('3.00 USD')
            ->assertSee('Active resources')
            ->assertSee('Unknown costs')
            ->assertSee('Not seen again')
            ->assertDontSee('20.00')
            ->assertDontSee('120.00');
    }

    public function test_without_a_price_the_cost_card_says_why_instead_of_showing_zero(): void
    {
        Resource::factory()->create();

        Livewire::test(CostOverview::class)
            ->assertSee(__('dashboard.cards.cost_none_help'))
            ->assertDontSee('0.00');
    }

    public function test_each_card_opens_the_list_it_counted(): void
    {
        $this->seedInventory();
        $html = Livewire::test(CostOverview::class)->html();

        $activeUrl = ResourceResource::getUrl('index', ['filters' => ['active' => ['isActive' => true]]]);
        $unknownUrl = ResourceResource::getUrl('index', ['filters' => ['active' => ['isActive' => true], 'cost_unknown' => ['isActive' => true]]]);
        $goneUrl = ResourceResource::getUrl('index', ['filters' => ['decommissioned' => ['isActive' => true]]]);

        foreach ([$activeUrl, $unknownUrl, $goneUrl] as $url) {
            $this->assertStringContainsString('href="'.e($url).'"', $html);
        }

        // The filters of those links give back the very resources the cards counted.
        Livewire::withQueryParams(['filters' => ['active' => ['isActive' => true], 'cost_unknown' => ['isActive' => true]]])
            ->test(ListResources::class)
            ->assertCanSeeTableRecords([$this->r['unknown']])
            ->assertCountTableRecords(1);

        Livewire::withQueryParams(['filters' => ['decommissioned' => ['isActive' => true]]])
            ->test(ListResources::class)
            ->assertCanSeeTableRecords([$this->r['gone'], $this->r['gone_unknown']])
            ->assertCountTableRecords(2);

        Livewire::withQueryParams(['filters' => ['active' => ['isActive' => true]]])
            ->test(ListResources::class)
            ->assertCountTableRecords(7);
    }

    public function test_the_provider_table_lists_the_cost_and_says_why_there_is_none(): void
    {
        $this->seedInventory();
        $empty = Provider::factory()->create(['label' => 'Empty']);
        $idle = Provider::factory()->create(['label' => 'Idle', 'billable' => false]);
        Resource::factory()->for($this->cloud)->create(['cost_exemption' => 'client']);

        $table = Livewire::test(CostByProvider::class)
            ->assertSee('Cloud')
            ->assertSee('15.30 EUR, 3.00 USD')
            ->assertSee('1.70 EUR')
            ->assertSee(__('resources.cost.not_billed'));

        $this->assertCount(4, $table->instance()->getTableRecords());

        $rows = collect(CostFigures::get()['providers'])->keyBy('id');
        $this->assertSame(0, $rows[$empty->id]['active']);
        $this->assertSame([], $rows[$empty->id]['totals']);
        $this->assertSame(6, $rows[$this->cloud->id]['active']);
    }

    public function test_a_provider_row_opens_its_active_resources(): void
    {
        $this->seedInventory();

        $component = Livewire::test(CostByProvider::class);
        $url = ResourceResource::getUrl('index', ['filters' => [
            'provider' => ['providers' => [(string) $this->cloud->id]],
            'active' => ['isActive' => true],
        ]]);

        $this->assertStringContainsString('href="'.e($url).'"', $component->html());

        Livewire::withQueryParams(['filters' => ['provider' => ['providers' => [(string) $this->cloud->id]], 'active' => ['isActive' => true]]])
            ->test(ListResources::class)
            ->assertCountTableRecords(5);
    }

    public function test_the_widgets_do_not_poll(): void
    {
        $this->seedInventory();

        $this->assertStringNotContainsString('wire:poll', Livewire::test(CostOverview::class)->html());
        $this->assertStringNotContainsString('wire:poll', Livewire::test(CostByProvider::class)->html());
    }

    public function test_the_heavy_figures_are_computed_once_then_dropped_when_the_inventory_changes(): void
    {
        $this->seedInventory();
        CostFigures::get();

        DB::enableQueryLog();
        CostFigures::get();
        $this->assertSame([], DB::getQueryLog(), 'a second read hits the cache, not the database');
        DB::disableQueryLog();

        $this->r['unknown']->update(['monthly_cost' => '4.00', 'cost_source' => 'manual']);

        $figures = CostFigures::get();
        $this->assertSame('21.00', $figures['totals']['EUR']);
        $this->assertSame(0, $figures['unknown']);
    }

    public function test_the_dashboard_page_registers_both_widgets(): void
    {
        $this->seedInventory();

        $this->get('/admin')->assertOk();
        $this->assertContains(CostOverview::class, Filament::getWidgets());
        $this->assertContains(CostByProvider::class, Filament::getWidgets());
    }
}
