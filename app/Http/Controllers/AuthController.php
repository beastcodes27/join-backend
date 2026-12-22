<?php

namespace App\Http\Controllers;

use App\Contracts\IdentityVerifier;
use App\Http\Requests\FirebaseLoginRequest;
use App\Http\Requests\GoogleCredentialRequest;
use App\Models\User;
use App\Services\GoogleSignIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AuthController extends Controller
{
    private const GOOGLE_STATE = 'google-sign-in:state:';

    private const GOOGLE_HANDOFF = 'google-sign-in:handoff:';

    public function login(FirebaseLoginRequest $request, IdentityVerifier $verifier): JsonResponse
    {
        $user = $this->resolveUser($verifier->verify($request->validated('id_token')));
        $this->establishSession($request, $user);

        return response()->json(['user' => $user]);
    }

    /** Web sign-in with the credential from Google Identity Services (the button or One Tap). */
    public function google(GoogleCredentialRequest $request, GoogleSignIn $google): JsonResponse
    {
        $user = $this->resolveUser($google->profile($request->validated('credential')));
        $this->establishSession($request, $user);

        return response()->json(['user' => $user]);
    }

    /**
     * Starts the app's sign-in: the app opens this in a browser sheet with a PKCE challenge and its
     * return address, and Google sends the browser back to googleCallback.
     */
    public function googleStart(Request $request, GoogleSignIn $google): RedirectResponse
    {
        $challenge = $request->query('code_challenge');
        $returnTo = $request->query('redirect_uri');
        abort_unless(is_string($challenge) && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $challenge), 400, 'Invalid sign-in request.');
        abort_unless(is_string($returnTo) && $this->isAppReturnAddress($returnTo), 400, 'Invalid sign-in request.');

        $state = Str::random(40);
        Cache::put(self::GOOGLE_STATE.$state, ['challenge' => $challenge, 'return_to' => $returnTo], now()->addMinutes(10));

        return redirect()->away($google->authorizationUrl($state));
    }

    /**
     * Google returns here. The account is resolved, then the app gets a one-time code it can only
     * redeem with the PKCE verifier, so a code caught by another app on the same scheme is useless.
     */
    public function googleCallback(Request $request, GoogleSignIn $google): RedirectResponse|Response
    {
        $state = $request->query('state');
        $pending = is_string($state) ? Cache::pull(self::GOOGLE_STATE.$state) : null;
        if (! is_array($pending)) {
            return response('This sign-in link has expired. Return to the app and try again.', 400)->header('Content-Type', 'text/plain');
        }

        $code = $request->query('code');
        if (! is_string($code) || $code === '') {
            return $this->returnToApp($pending['return_to'], ['error' => 'cancelled']);
        }

        try {
            $user = $this->resolveUser($google->profile($google->idTokenFromCode($code)));
        } catch (ValidationException) {
            return $this->returnToApp($pending['return_to'], ['error' => 'failed']);
        } catch (HttpException $exception) {
            return $this->returnToApp($pending['return_to'], ['error' => $exception->getStatusCode() === 403 ? 'unavailable' : 'failed']);
        }

        $handoff = Str::random(48);
        Cache::put(self::GOOGLE_HANDOFF.$handoff, ['user_id' => $user->id, 'challenge' => $pending['challenge']], now()->addMinutes(2));

        return $this->returnToApp($pending['return_to'], ['code' => $handoff]);
    }

    /** The app redeems the one-time code with its PKCE verifier for a signed-in session. */
    public function googleRedeem(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:100'],
            'code_verifier' => ['required', 'string', 'regex:/\A[A-Za-z0-9._~-]{43,128}\z/'],
        ]);
        $pending = Cache::pull(self::GOOGLE_HANDOFF.$data['code']);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $data['code_verifier'], true)), '+/', '-_'), '=');
        if (! is_array($pending) || ! hash_equals($pending['challenge'], $challenge)) {
            throw ValidationException::withMessages(['code' => 'This sign-in has expired. Please try again.']);
        }

        $user = User::find($pending['user_id']);
        abort_unless($user && $user->status === 'active', 403, 'This account is unavailable.');
        $this->establishSession($request, $user);

        return response()->json(['user' => $user]);
    }

    /**
     * Finds the account for a verified Google identity. Only the verified UID links accounts, except
     * that an older password account with the same Google-verified email is claimed once, so people who
     * registered with a password before sign-in became Google only keep their meetings.
     *
     * @param  array{firebase_uid: string, name: string, email: string, avatar: ?string}  $profile
     */
    private function resolveUser(array $profile): User
    {
        $user = User::where('firebase_uid', $profile['firebase_uid'])->first()
            ?? User::whereNull('firebase_uid')->whereRaw('lower(email) = ?', [mb_strtolower($profile['email'])])->first()
            ?? new User;
        abort_if($user->exists && $user->status !== 'active', 403, 'This account is unavailable.');
        abort_if(User::whereKeyNot($user->id ?? 0)->whereRaw('lower(email) = ?', [mb_strtolower($profile['email'])])->exists(), 409,
            'This email address already belongs to an account linked to a different Google sign-in.');
        $user->fill($profile);
        $user->password = null;
        $user->save();

        return $user;
    }

    private function isAppReturnAddress(string $address): bool
    {
        if (strlen($address) > 512 || preg_match('/[\s#]/', $address)) {
            return false;
        }
        foreach (config('meeting.google_app_redirects') as $prefix) {
            if ($prefix !== '' && str_starts_with($address, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, string>  $parameters */
    private function returnToApp(string $address, array $parameters): RedirectResponse
    {
        return redirect()->away($address.(str_contains($address, '?') ? '&' : '?').http_build_query($parameters));
    }

    private function establishSession(Request $request, User $user): void
    {
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('authenticated_at', time());
    }

    public function csrf(Request $request): JsonResponse
    {
        return response()->json(['csrf_token' => $request->session()->token()]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $request->user()]);
    }

    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
