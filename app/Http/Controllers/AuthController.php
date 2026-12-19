<?php

namespace App\Http\Controllers;

use App\Contracts\IdentityVerifier;
use App\Http\Requests\FirebaseLoginRequest;
use App\Http\Requests\PasswordLoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = User::create([
            'name' => $data['username'],
            'username' => $data['username'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'email_verified_at' => now(),
            'status' => 'active',
        ]);
        $this->establishSession($request, $user);

        return response()->json(['user' => $user], 201);
    }

    public function passwordLogin(PasswordLoginRequest $request): JsonResponse
    {
        if (! Auth::guard('web')->attempt($request->validated())) {
            throw ValidationException::withMessages(['email' => 'The provided credentials are incorrect.']);
        }
        $user = $request->user();
        if ($user->status !== 'active') {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            abort(403, 'This account is unavailable.');
        }
        $request->session()->regenerate();
        $request->session()->put('authenticated_at', time());

        return response()->json(['user' => $user]);
    }

    public function login(FirebaseLoginRequest $request, IdentityVerifier $verifier): JsonResponse
    {
        $profile = $verifier->verify($request->validated('id_token'));
        // Only the verified UID links accounts. Never merge accounts by a client-supplied email.
        $user = User::firstOrNew(['firebase_uid' => $profile['firebase_uid']]);
        abort_if($user->exists && $user->status !== 'active', 403, 'This account is unavailable.');
        $user->fill($profile);
        $user->save();
        $this->establishSession($request, $user);

        return response()->json(['user' => $user]);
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
