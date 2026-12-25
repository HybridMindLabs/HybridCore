<?php

namespace App\Http\Controllers\Web\Auth;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\ConnectedAccountService;
use App\Services\Auth\LoginSecurityService;
use App\Services\Auth\OAuthProviderRegistry;
use App\Services\Extensions\Registries\HookRegistry;
use App\Services\SettingsService;
use App\Support\Hooks;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

/**
 * Core OAuth login: Discord and Steam. Credentials are admin-configurable
 * (SettingsService), never read from .env — injected into config() per
 * request so Socialite's drivers pick them up transparently.
 *
 * Steam (OpenID, not real OAuth2) never returns an email. When that happens
 * for a brand-new account, we stash the profile in the session and send the
 * user to /auth/complete-profile to supply one before the account is created.
 */
class SocialAuthController extends Controller
{
    public function __construct(
        private readonly OAuthProviderRegistry $registry,
        private readonly ConnectedAccountService $accounts,
        private readonly SettingsService $settings,
        private readonly LoginSecurityService $security,
    ) {}

    // Socialite's drivers build this with Symfony's RedirectResponse directly,
    // never Laravel's subclass — the narrower Illuminate type would be a lie.
    public function redirect(string $provider): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        $this->configureProvider($provider);

        return Socialite::driver($provider)->redirect();
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        $this->configureProvider($provider);

        try {
            $socialUser = Socialite::driver($provider)->user();
        } catch (Throwable) {
            return redirect()->route('login')->with('error', __('auth.oauth_failed'));
        }

        $providerId = (string) $socialUser->getId();

        // Already linked to an account — log them in (enforcing ban, lockout, 2FA).
        $existing = $this->accounts->findUser($provider, $providerId);
        if ($existing) {
            $this->accounts->connect($existing, $provider, $this->profileData($socialUser));

            return $this->completeOAuthLogin($request, $existing);
        }

        // Logged-in user connecting an additional provider.
        if ($request->user()) {
            try {
                $this->accounts->connect($request->user(), $provider, $this->profileData($socialUser));
            } catch (\DomainException) {
                return redirect()->route('account.index')->with('error', __('account.oauth_already_linked'));
            }

            return redirect()->route('account.index')->with('success', __('account.account_connected'));
        }

        if (! $this->security->registrationEnabled()) {
            return redirect()->route('login')->with('error', __('auth.registration_disabled'));
        }

        $email = $socialUser->getEmail();

        // No email (Steam) — stash the profile, ask the user to supply one.
        if (! $email) {
            $request->session()->put('oauth.pending', [
                'provider' => $provider,
                'provider_user_id' => $providerId,
                'name' => $socialUser->getName() ?: $socialUser->getNickname(),
                'avatar' => $socialUser->getAvatar(),
                // getRaw() is on every concrete Socialite provider but not the
                // interface itself.
                'raw' => $socialUser->getRaw(), // @phpstan-ignore method.notFound
            ]);

            return redirect()->route('oauth.complete-profile');
        }

        // Never silently auto-link an unauthenticated OAuth login to an existing
        // account by email — prevents account takeover via unverified provider emails
        // and prevents bypassing passwords / 2FA.
        if (User::where('email', $email)->exists()) {
            return redirect()->route('login')->with(
                'error',
                'An account with this email already exists. Please sign in and connect '.ucfirst($provider).' from Account Settings.',
            );
        }

        $raw = $socialUser->getRaw(); // @phpstan-ignore method.notFound
        $emailVerified = is_array($raw) && ($raw['verified'] ?? false) === true;

        $displayName = $socialUser->getName() ?: $socialUser->getNickname() ?: $email;

        $user = User::create([
            'name' => $displayName,
            'username' => $this->generateUniqueUsername($displayName),
            'email' => $email,
            'password' => Hash::make(Str::random(40)),
            'email_verified_at' => $emailVerified ? now() : null,
        ]);

        $this->attachDefaultRole($user);
        $this->accounts->connect($user, $provider, $this->profileData($socialUser));

        if (! $emailVerified && $this->security->emailVerificationRequired()) {
            event(new Registered($user));
        }

        app(HookRegistry::class)->fire(Hooks::USER_REGISTERED, $user);

        return $this->completeOAuthLogin($request, $user);
    }

    public function showCompleteProfile(Request $request): Response|RedirectResponse
    {
        if (! $request->session()->has('oauth.pending')) {
            return redirect()->route('login');
        }

        return Inertia::render('Auth/CompleteProfile');
    }

    public function storeCompleteProfile(Request $request): RedirectResponse
    {
        $pending = $request->session()->get('oauth.pending');
        abort_unless($pending, 419);

        if (! $this->security->registrationEnabled()) {
            $request->session()->forget('oauth.pending');

            return redirect()->route('login')->with('error', __('auth.registration_disabled'));
        }

        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
        ]);

        $user = User::create([
            'name' => $pending['name'] ?? 'Player',
            'username' => $this->generateUniqueUsername($pending['name'] ?? 'player'),
            'email' => $data['email'],
            'password' => Hash::make(Str::random(40)),
            'email_verified_at' => null,
        ]);

        $this->attachDefaultRole($user);

        $this->accounts->connect($user, $pending['provider'], [
            'provider_user_id' => $pending['provider_user_id'],
            'provider_username' => $pending['name'] ?? null,
            'avatar_url' => $pending['avatar'] ?? null,
            'raw_profile' => $pending['raw'] ?? null,
        ]);

        if ($this->security->emailVerificationRequired()) {
            event(new Registered($user));
        }

        app(HookRegistry::class)->fire(Hooks::USER_REGISTERED, $user);

        $request->session()->forget('oauth.pending');

        return $this->completeOAuthLogin($request, $user, route('account.index'));
    }

    private function completeOAuthLogin(Request $request, User $user, ?string $redirectTo = null): RedirectResponse
    {
        if ($user->isBanned()) {
            return redirect()->route('login')->with('error', __('auth.account_banned'));
        }

        if ($user->isLockedOut()) {
            $minutes = $this->security->lockoutRemainingMinutes($user);

            return redirect()->route('login')->with('error', __('auth.account_locked', ['minutes' => $minutes]));
        }

        if ($user->hasTwoFactorEnabled()) {
            $request->session()->regenerate();
            $request->session()->put('2fa_user_id', $user->id);
            $request->session()->put('2fa_remember', true);

            return redirect()->route('auth.2fa.challenge');
        }

        Auth::login($user, true);
        $request->session()->regenerate();
        $this->security->recordLogin($user, $request);
        app(HookRegistry::class)->fire(Hooks::USER_LOGIN, $user);

        return $redirectTo
            ? redirect($redirectTo)
            : redirect()->intended(route('account.index'));
    }

    private function generateUniqueUsername(string $seed): string
    {
        $base = preg_replace('/[^a-z0-9_-]/i', '', strtolower(explode(' ', $seed)[0])) ?: 'player';
        $username = $base;
        $i = 2;
        while (User::where('username', $username)->exists()) {
            $username = $base.'_'.$i++;
        }

        return $username;
    }

    private function attachDefaultRole(User $user): void
    {
        $role = Role::where('slug', $this->security->defaultUserRoleSlug())->first();
        if ($role) {
            $user->roles()->syncWithoutDetaching([$role->id => ['is_primary' => true]]);
        }
    }

    private function configureProvider(string $provider): void
    {
        abort_unless($this->registry->isEnabled($provider), 403, __('auth.oauth_disabled'));

        $def = $this->registry->get($provider);

        config(["services.{$provider}" => [
            'client_id' => $this->settings->get($def['client_id_setting']),
            'client_secret' => $this->settings->get($def['client_secret_setting']),
            'redirect' => route("oauth.{$provider}.callback"),
        ]]);
    }

    /** @return array<string, mixed> */
    private function profileData(SocialiteUser $socialUser): array
    {
        return [
            'provider_user_id' => (string) $socialUser->getId(),
            'provider_username' => $socialUser->getNickname() ?: $socialUser->getName(),
            'provider_email' => $socialUser->getEmail(),
            'avatar_url' => $socialUser->getAvatar(),
            'access_token' => $socialUser->token ?? null,
            'refresh_token' => $socialUser->refreshToken ?? null,
            'raw_profile' => $socialUser->getRaw(), // @phpstan-ignore method.notFound
        ];
    }
}
