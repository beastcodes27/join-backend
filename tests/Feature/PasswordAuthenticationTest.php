<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PasswordAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private function submit(string $uri, array $payload): TestResponse
    {
        $csrf = bin2hex(random_bytes(20));

        return $this->withSession(['_token' => $csrf])->postJson($uri, ['_token' => $csrf] + $payload);
    }

    public function test_registration_creates_an_account_and_authenticates_the_user(): void
    {
        $response = $this->submit('/api/v1/auth/register', [
            'username' => 'amina.dev',
            'email' => 'amina@example.test',
            'password' => 'correct-horse-battery',
        ])->assertCreated()->assertJsonPath('user.username', 'amina.dev')->assertJsonPath('user.email', 'amina@example.test');

        $this->assertArrayNotHasKey('password', $response->json('user'));
        $user = User::firstOrFail();
        $this->assertSame('amina.dev', $user->name);
        $this->assertTrue(Hash::check('correct-horse-battery', $user->password));
        $this->assertAuthenticatedAs($user);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.email', 'amina@example.test');
    }

    public function test_registration_rejects_duplicate_username_or_email(): void
    {
        User::factory()->create(['username' => 'taken', 'email' => 'taken@example.test']);

        $this->submit('/api/v1/auth/register', [
            'username' => 'taken',
            'email' => 'new@example.test',
            'password' => 'correct-horse-battery',
        ])->assertUnprocessable()->assertJsonValidationErrors('username');

        $this->submit('/api/v1/auth/register', [
            'username' => 'fresh',
            'email' => 'taken@example.test',
            'password' => 'correct-horse-battery',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('users', 1);
        $this->assertGuest();
    }

    public function test_registration_validates_input(): void
    {
        $this->submit('/api/v1/auth/register', [
            'username' => 'a!',
            'email' => 'not-an-email',
            'password' => 'short',
        ])->assertUnprocessable()->assertJsonValidationErrors(['username', 'email', 'password']);

        $this->assertDatabaseCount('users', 0);
        $this->assertGuest();
    }

    public function test_login_with_correct_credentials_establishes_a_session(): void
    {
        $user = User::factory()->create(['email' => 'signin@example.test', 'password' => Hash::make('correct-horse-battery')]);

        $this->submit('/api/v1/auth/login', [
            'email' => 'signin@example.test',
            'password' => 'correct-horse-battery',
        ])->assertOk()->assertJsonPath('user.id', $user->id);

        $this->assertAuthenticatedAs($user);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.email', 'signin@example.test');
    }

    public function test_login_rejects_wrong_credentials_without_a_session(): void
    {
        User::factory()->create(['email' => 'signin@example.test', 'password' => Hash::make('correct-horse-battery')]);

        $this->submit('/api/v1/auth/login', [
            'email' => 'signin@example.test',
            'password' => 'wrong-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertGuest();
    }

    public function test_inactive_accounts_cannot_sign_in(): void
    {
        User::factory()->create([
            'email' => 'suspended@example.test',
            'password' => Hash::make('correct-horse-battery'),
            'status' => 'suspended',
        ]);

        $this->submit('/api/v1/auth/login', [
            'email' => 'suspended@example.test',
            'password' => 'correct-horse-battery',
        ])->assertForbidden();

        $this->assertGuest();
    }

    public function test_logout_invalidates_the_session(): void
    {
        $user = User::factory()->create(['password' => Hash::make('correct-horse-battery')]);

        $this->submit('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'correct-horse-battery',
        ])->assertOk();

        $this->submit('/api/v1/auth/logout', [])->assertNoContent();

        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }
}
