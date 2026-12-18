<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    private function assertProtected(TestResponse $response): void
    {
        foreach (SecurityHeaders::HEADERS as $name => $value) {
            $response->assertHeader($name, $value);
        }
    }

    public function test_every_kind_of_answer_forbids_framing_and_type_guessing(): void
    {
        $this->assertProtected($this->get('/admin/login')->assertOk());
        $this->assertProtected($this->get('/admin')->assertRedirect());
        $this->assertProtected($this->get('/up')->assertOk());
        $this->assertProtected($this->get('/does-not-exist')->assertNotFound());
        $this->assertProtected($this->actingAs(User::factory()->create())->get('/admin')->assertOk());
    }
}
