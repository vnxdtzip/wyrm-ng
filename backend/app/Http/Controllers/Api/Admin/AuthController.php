<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Admin API authentication.
 *
 * - auth/login   → Sanctum personal access token (scripts, integrations).
 * - auth/session → cookie session for the web panel (Sanctum SPA mode: the
 *                  HttpOnly session cookie plus CSRF token never expose a
 *                  bearer token to JavaScript).
 */
class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $user = $this->authenticate($request);

        $minutes = config('sanctum.expiration');
        $expiresAt = $minutes ? now()->addMinutes((int) $minutes) : null;
        $token = $user->createToken($request->input('device_name') ?: 'admin-api', ['*'], $expiresAt);

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt?->utc()->toIso8601ZuluString(),
            'user' => new UserResource($user),
        ]);
    }

    public function sessionLogin(LoginRequest $request): JsonResponse
    {
        // Sessions only exist for requests Sanctum considers first-party.
        if (! $request->hasSession()) {
            return response()->json([
                'message' => 'Session login requires access through the panel itself. Add this address to SANCTUM_STATEFUL_DOMAINS.',
            ], 400);
        }

        $user = $this->authenticate($request);
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['user' => new UserResource($user)]);
    }

    public function logout(Request $request): Response
    {
        $token = $request->user()->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->noContent();
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    private function authenticate(LoginRequest $request): User
    {
        $user = User::query()->where('email', $request->string('email')->value())->first();

        // Same answer for unknown user, wrong password and deactivated user.
        if ($user === null || ! Hash::check($request->string('password')->value(), $user->password) || ! $user->is_active) {
            throw ValidationException::withMessages(['email' => [__('auth.failed')]]);
        }

        return $user;
    }
}
