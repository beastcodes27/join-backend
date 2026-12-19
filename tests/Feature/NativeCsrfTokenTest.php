<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NativeCsrfTokenTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_returns_the_session_csrf_token_for_native_clients(): void
    {
        $response = $this->getJson('/api/v1/auth/csrf')->assertOk();

        $this->assertSame(session()->token(), $response->json('csrf_token'));
        $this->assertSame(40, strlen($response->json('csrf_token')));
    }

    public function test_the_token_follows_the_session_after_logout(): void
    {
        $user = User::factory()->create();
        $before = $this->actingAs($user)->withSession(['authenticated_at' => time()])->getJson('/api/v1/auth/csrf')->json('csrf_token');

        $this->postJson('/api/v1/auth/logout')->assertNoContent();

        $after = $this->getJson('/api/v1/auth/csrf')->json('csrf_token');
        $this->assertNotSame($before, $after);
        $this->assertSame(session()->token(), $after);
    }
}
