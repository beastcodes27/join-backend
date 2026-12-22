<?php

namespace Tests\Feature;

use App\Contracts\IdentityVerifier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class GoogleSignInTest extends TestCase
{
    use RefreshDatabase;

    private const SIGN_IN_WITH_IDP = 'https://identitytoolkit.googleapis.com/v1/accounts:signInWithIdp*';

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    /** @var array{firebase_uid: string, name: string, email: string, avatar: ?string} */
    private array $profile = ['firebase_uid' => 'firebase-uid-1', 'name' => 'Asha Google', 'email' => 'asha@example.test', 'avatar' => null];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://meet.example.test',
            'meeting.firebase_web_api_key' => 'web-api-key',
            'meeting.google_client_id' => 'client-id.apps.googleusercontent.com',
            'meeting.google_client_secret' => 'client-secret',
            'meeting.google_app_redirects' => ['joinmeeting://', 'exp://'],
        ]);
        Http::preventStrayRequests();
    }

    /** The Firebase exchange returns an ID token that the (mocked) verifier turns into the profile. */
    private function googleAccepts(?array $profile = null): void
    {
        Http::fake([
            self::SIGN_IN_WITH_IDP => Http::response(['idToken' => 'firebase-id-token', 'providerId' => 'google.com', 'localId' => 'firebase-uid-1']),
            self::TOKEN => Http::response(['id_token' => 'google-id-token']),
        ]);
        $this->app->instance(IdentityVerifier::class, Mockery::mock(IdentityVerifier::class)
            ->shouldReceive('verify')->with('firebase-id-token')->andReturn($profile ?? $this->profile)->getMock());
    }

    private function webSignIn(string $credential = 'google-id-token'): TestResponse
    {
        $csrf = bin2hex(random_bytes(20));

        return $this->withSession(['_token' => $csrf])->postJson('/api/v1/auth/google', ['_token' => $csrf, 'credential' => $credential]);
    }

    /** @return array{0: string, 1: string} The verifier and its S256 challenge. */
    private function pkce(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
    }

    /** Runs start and callback as the browser sheet would, returning the app return address. */
    private function appFlow(string $challenge, string $returnTo = 'joinmeeting://auth'): string
    {
        $google = $this->get('/api/v1/auth/google/start?'.http_build_query(['code_challenge' => $challenge, 'redirect_uri' => $returnTo]))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($google, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $google);
        $this->assertSame('https://meet.example.test/api/v1/auth/google/callback', $query['redirect_uri']);

        return $this->get('/api/v1/auth/google/callback?'.http_build_query(['state' => $query['state'], 'code' => 'google-code']))->assertRedirect()->headers->get('Location');
    }

    private function redeem(string $code, string $verifier): TestResponse
    {
        $csrf = bin2hex(random_bytes(20));

        return $this->withSession(['_token' => $csrf])->postJson('/api/v1/auth/google/redeem', ['_token' => $csrf, 'code' => $code, 'code_verifier' => $verifier]);
    }

    public function test_web_credential_signs_in_through_the_firebase_identity(): void
    {
        $this->googleAccepts();

        $this->webSignIn()->assertOk()->assertJsonPath('user.email', 'asha@example.test');

        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['firebase_uid' => 'firebase-uid-1', 'email' => 'asha@example.test']);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://identitytoolkit.googleapis.com/v1/accounts:signInWithIdp?key=web-api-key')
            && $request['postBody'] === 'id_token=google-id-token&providerId=google.com'
            && $request['requestUri'] === 'https://meet.example.test');
    }

    public function test_existing_google_account_keeps_its_record(): void
    {
        $user = User::factory()->create(['firebase_uid' => 'firebase-uid-1', 'email' => 'asha@example.test', 'password' => null]);
        $this->googleAccepts(array_merge($this->profile, ['name' => 'New Name']));

        $this->webSignIn()->assertOk()->assertJsonPath('user.id', $user->id)->assertJsonPath('user.name', 'New Name');

        $this->assertDatabaseCount('users', 1);
    }

    public function test_password_account_with_the_verified_email_is_claimed_and_its_password_cleared(): void
    {
        $user = User::factory()->create(['email' => 'Asha@Example.test', 'username' => 'asha']);
        $this->googleAccepts();

        $this->webSignIn()->assertOk()->assertJsonPath('user.id', $user->id);

        $user->refresh();
        $this->assertSame('firebase-uid-1', $user->firebase_uid);
        $this->assertNull($user->password);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_an_account_already_linked_to_another_google_identity_is_not_taken_over(): void
    {
        User::factory()->create(['firebase_uid' => 'someone-else', 'email' => 'asha@example.test']);
        $this->googleAccepts();

        $this->webSignIn()->assertStatus(409);

        $this->assertDatabaseHas('users', ['firebase_uid' => 'someone-else', 'email' => 'asha@example.test']);
        $this->assertDatabaseCount('users', 1);
        $this->assertGuest();
    }

    public function test_suspended_account_cannot_sign_in(): void
    {
        User::factory()->create(['firebase_uid' => 'firebase-uid-1', 'status' => 'suspended']);
        $this->googleAccepts();

        $this->webSignIn()->assertForbidden();

        $this->assertGuest();
    }

    public function test_rejected_google_credential_never_creates_an_account(): void
    {
        Http::fake([self::SIGN_IN_WITH_IDP => Http::response(['error' => ['message' => 'INVALID_IDP_RESPONSE : bad token']], 400)]);

        $this->webSignIn('forged')->assertUnprocessable()->assertJsonValidationErrors('credential');

        $this->assertDatabaseCount('users', 0);
        $this->assertGuest();
    }

    public function test_firebase_verification_failure_never_creates_a_session(): void
    {
        Http::fake([self::SIGN_IN_WITH_IDP => Http::response(['idToken' => 'firebase-id-token', 'providerId' => 'google.com'])]);
        $this->app->instance(IdentityVerifier::class, Mockery::mock(IdentityVerifier::class)
            ->shouldReceive('verify')->andThrow(ValidationException::withMessages(['id_token' => 'A verified Google account is required.']))->getMock());

        $this->webSignIn()->assertUnprocessable();

        $this->assertGuest();
    }

    public function test_google_outage_fails_closed(): void
    {
        Http::fake([self::SIGN_IN_WITH_IDP => Http::response([], 503)]);

        $this->webSignIn()->assertStatus(503);

        $this->assertGuest();
    }

    public function test_password_sign_in_and_registration_are_gone(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'a@example.test', 'password' => 'secret'])->assertNotFound();
        $this->postJson('/api/v1/auth/register', ['username' => 'a', 'email' => 'a@example.test', 'password' => 'secret'])->assertNotFound();
    }

    public function test_app_flow_signs_in_with_the_matching_verifier(): void
    {
        $this->googleAccepts();
        [$verifier, $challenge] = $this->pkce();

        $returned = $this->appFlow($challenge);

        $this->assertStringStartsWith('joinmeeting://auth?code=', $returned);
        $this->assertGuest();
        parse_str((string) parse_url($returned, PHP_URL_QUERY), $query);
        $this->redeem($query['code'], $verifier)->assertOk()->assertJsonPath('user.email', 'asha@example.test');
        $this->assertAuthenticated();
        Http::assertSent(fn (Request $request): bool => $request->url() === self::TOKEN
            && $request['code'] === 'google-code' && $request['client_secret'] === 'client-secret'
            && $request['redirect_uri'] === 'https://meet.example.test/api/v1/auth/google/callback');
    }

    public function test_app_code_is_useless_without_the_verifier_and_works_only_once(): void
    {
        $this->googleAccepts();
        [$verifier, $challenge] = $this->pkce();
        parse_str((string) parse_url($this->appFlow($challenge), PHP_URL_QUERY), $query);

        $this->redeem($query['code'], $this->pkce()[0])->assertUnprocessable();
        $this->redeem($query['code'], $verifier)->assertUnprocessable();

        $this->assertGuest();
    }

    public function test_expo_go_return_address_is_allowed_during_development(): void
    {
        $this->googleAccepts();

        $this->assertStringStartsWith('exp://192.168.0.2:8081/--/auth?code=', $this->appFlow($this->pkce()[1], 'exp://192.168.0.2:8081/--/auth'));
    }

    public function test_start_rejects_foreign_return_addresses_and_bad_challenges(): void
    {
        [, $challenge] = $this->pkce();

        foreach (['https://attacker.example/steal', 'javascript:alert(1)', 'joinmeeting://auth#x'] as $returnTo) {
            $this->get('/api/v1/auth/google/start?'.http_build_query(['code_challenge' => $challenge, 'redirect_uri' => $returnTo]))->assertStatus(400);
        }
        $this->get('/api/v1/auth/google/start?'.http_build_query(['code_challenge' => 'short', 'redirect_uri' => 'joinmeeting://auth']))->assertStatus(400);
    }

    public function test_callback_with_unknown_state_is_refused(): void
    {
        $this->get('/api/v1/auth/google/callback?state=forged&code=google-code')->assertStatus(400);

        Http::assertNothingSent();
    }

    public function test_cancelled_consent_returns_to_the_app_with_an_error(): void
    {
        $google = $this->get('/api/v1/auth/google/start?'.http_build_query(['code_challenge' => $this->pkce()[1], 'redirect_uri' => 'joinmeeting://auth']))->headers->get('Location');
        parse_str((string) parse_url($google, PHP_URL_QUERY), $query);

        $this->get('/api/v1/auth/google/callback?'.http_build_query(['state' => $query['state'], 'error' => 'access_denied']))
            ->assertRedirect('joinmeeting://auth?error=cancelled');
    }

    public function test_suspended_account_returns_to_the_app_as_unavailable(): void
    {
        User::factory()->create(['firebase_uid' => 'firebase-uid-1', 'status' => 'suspended']);
        $this->googleAccepts();

        $this->assertSame('joinmeeting://auth?error=unavailable', $this->appFlow($this->pkce()[1]));
    }
}
