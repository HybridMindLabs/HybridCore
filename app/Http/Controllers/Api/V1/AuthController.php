<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\UserResource;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\LoginSecurityService;
use App\Services\Extensions\Registries\HookRegistry;
use App\Support\Hooks;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    /** Default least-privilege abilities issued to interactive API tokens. */
    private const DEFAULT_ABILITIES = ['notifications:read', 'notifications:write'];

    public function __construct(private readonly LoginSecurityService $security) {}

    public function login(Request $request): JsonResponse
    {
        $inputKey = $request->has('login') ? 'login' : 'email';

        $request->validate([
            $inputKey => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $login = trim((string) $request->input($inputKey));
        $user = User::findForAuth($login);

        if ($user && $user->isBanned()) {
            return response()->json(['message' => 'This account has been banned.'], 403);
        }

        if ($user && $user->isLockedOut()) {
            $minutes = $this->security->lockoutRemainingMinutes($user);

            return response()->json([
                'message' => __('auth.account_locked', ['minutes' => $minutes]),
            ], 429);
        }

        if (! $user || ! Hash::check((string) $request->password, $user->password)) {
            if ($user) {
                $this->security->recordFailedAttempt($user);
            }

            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        if ($user->hasTwoFactorEnabled()) {
            return response()->json([
                'message' => 'Two-factor authentication is enabled on this account. Sign in via the web interface or use a personal API token.',
            ], 403);
        }

        $this->security->recordLogin($user, $request);

        $token = $user->createToken('api', self::DEFAULT_ABILITIES)->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => new UserResource($user->loadMissing('roles')),
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        if (! $this->security->registrationEnabled()) {
            return response()->json(['message' => 'Registration is currently disabled.'], 403);
        }

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', $this->security->passwordRules(), 'confirmed'],
        ]);

        $base = preg_replace('/[^a-z0-9_-]/i', '', strtolower(explode(' ', (string) $request->name)[0])) ?: 'user';
        $username = $base;
        $i = 2;
        while (User::where('username', $username)->exists()) {
            $username = $base.'_'.$i++;
        }

        $user = User::create([
            'name' => $request->name,
            'username' => $username,
            'email' => $request->email,
            'password' => Hash::make((string) $request->password),
            'password_set_at' => now(),
        ]);

        $role = Role::where('slug', $this->security->defaultUserRoleSlug())->first();
        if ($role) {
            $user->roles()->syncWithoutDetaching([$role->id => ['is_primary' => true]]);
        }

        if ($this->security->emailVerificationRequired()) {
            event(new Registered($user));
        }

        app(HookRegistry::class)->fire(Hooks::USER_REGISTERED, $user);

        $token = $user->createToken('api', self::DEFAULT_ABILITIES)->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => new UserResource($user->loadMissing('roles')),
        ], 201);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(null, 204);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(new UserResource($request->user()->loadMissing('roles')));
    }
}
