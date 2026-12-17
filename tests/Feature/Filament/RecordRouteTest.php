<?php

namespace Tests\Feature\Filament;

use App\Models\Resource;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecordRouteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    public function test_a_word_that_is_not_an_identifier_is_a_404_not_a_database_error(): void
    {
        // Resources has a view route but no create page: "create" falls into {record}.
        $this->get('/admin/resources/create')->assertNotFound();
    }

    public function test_every_resource_of_the_panel_answers_404_to_a_record_that_is_not_numeric(): void
    {
        $resources = Filament::getResources();
        $this->assertNotEmpty($resources);

        foreach ($resources as $resource) {
            $index = $resource::getUrl('index', panel: 'admin');

            $this->get("{$index}/not-an-id")->assertNotFound();
            $this->get("{$index}/not-an-id/edit")->assertNotFound();
        }
    }

    public function test_a_numeric_record_still_resolves(): void
    {
        $resource = Resource::factory()->create();

        $this->get("/admin/resources/{$resource->getKey()}")->assertOk();
    }
}
