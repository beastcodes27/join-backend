<?php

namespace App\Services;

use App\Contracts\IdentityVerifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Google Identity Services sign-in. A Google ID token, from the web button or from the app's
 * authorization-code flow, is exchanged for the matching Firebase identity so accounts keep the
 * same Firebase UID they had with the earlier Firebase sign-in, then verified as before.
 */
class GoogleSignIn
{
    private const SIGN_IN_WITH_IDP = 'https://identitytoolkit.googleapis.com/v1/accounts:signInWithIdp';

    private const AUTHORIZE = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    public function __construct(private IdentityVerifier $verifier) {}

    /** @return array{firebase_uid: string, name: string, email: string, avatar: ?string} */
    public function profile(string $googleIdToken): array
    {
        $apiKey = config('meeting.firebase_web_api_key');
        abort_unless(is_string($apiKey) && $apiKey !== '', 503, 'Google sign-in is not configured on the server.');

        try {
            $response = Http::acceptJson()->asJson()->connectTimeout(5)->timeout(10)
                ->withOptions(['allow_redirects' => false])
                ->withQueryParameters(['key' => $apiKey])
                ->post(self::SIGN_IN_WITH_IDP, [
                    'postBody' => http_build_query(['id_token' => $googleIdToken, 'providerId' => 'google.com']),
                    'requestUri' => config('app.url'),
                    'returnSecureToken' => true,
                ]);
        } catch (ConnectionException) {
            abort(503, 'Cannot reach Google to verify your sign-in. Please try again.');
        }

        if (! $response->successful()) {
            $error = $response->json('error.message');
            if (is_string($error) && in_array(explode(' : ', $error)[0], ['INVALID_IDP_RESPONSE', 'INVALID_ID_TOKEN', 'USER_DISABLED', 'MISSING_OR_INVALID_NONCE'], true)) {
                $this->invalidCredential();
            }
            abort(503, 'Google sign-in is temporarily unavailable. Please try again.');
        }

        $idToken = $response->json('idToken');
        if (! is_string($idToken) || $idToken === '' || $response->json('providerId') !== 'google.com') {
            $this->invalidCredential();
        }

        return $this->verifier->verify($idToken);
    }

    public function authorizationUrl(string $state): string
    {
        return self::AUTHORIZE.'?'.http_build_query([
            'client_id' => $this->clientId(),
            'redirect_uri' => $this->callbackUrl(),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'prompt' => 'select_account',
        ]);
    }

    /** Exchanges the app flow's authorization code for the Google ID token. */
    public function idTokenFromCode(string $code): string
    {
        $secret = config('meeting.google_client_secret');
        abort_unless(is_string($secret) && $secret !== '', 503, 'Google sign-in for the app is not configured on the server.');

        try {
            $response = Http::acceptJson()->asForm()->connectTimeout(5)->timeout(10)
                ->withOptions(['allow_redirects' => false])
                ->post(self::TOKEN, [
                    'code' => $code,
                    'client_id' => $this->clientId(),
                    'client_secret' => $secret,
                    'redirect_uri' => $this->callbackUrl(),
                    'grant_type' => 'authorization_code',
                ]);
        } catch (ConnectionException) {
            abort(503, 'Cannot reach Google to verify your sign-in. Please try again.');
        }

        $idToken = $response->json('id_token');
        if ($response->json('error') === 'invalid_grant') {
            $this->invalidCredential();
        }
        abort_unless($response->successful() && is_string($idToken) && $idToken !== '', 503, 'Google sign-in is temporarily unavailable. Please try again.');

        return $idToken;
    }

    public function clientId(): string
    {
        $clientId = config('meeting.google_client_id');
        abort_unless(is_string($clientId) && $clientId !== '', 503, 'Google sign-in is not configured on the server.');

        return $clientId;
    }

    public function callbackUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/auth/google/callback';
    }

    private function invalidCredential(): never
    {
        throw ValidationException::withMessages(['credential' => 'Your Google sign-in could not be verified. Please try again.']);
    }
}
