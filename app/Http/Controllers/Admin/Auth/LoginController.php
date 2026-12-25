<?php

namespace App\Http\Controllers\Admin\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\LoginSecurityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    public function __construct(private readonly LoginSecurityService $security) {}

    public function create(): Response|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('admin.dashboard');
        }

        return Inertia::render('Admin/Auth/Login');
    }

    public function store(Request $request): RedirectResponse
    {
        $inputKey = $request->has('login') ? 'login' : 'email';

        $credentials = $request->validate([
            $inputKey => ['required', 'string'],
            'password' => ['required'],
        ]);

        $login = trim((string) $credentials[$inputKey]);
        $remember = $request->boolean('remember');

        $existing = User::findForAuth($login);

        if ($existing && $existing->isLockedOut()) {
            throw ValidationException::withMessages([
                $inputKey => __('auth.locked', ['minutes' => $this->security->lockoutRemainingMinutes($existing)]),
            ]);
        }

        $attemptCredentials = [
            'email' => $existing ? $existing->email : $login,
            'password' => $credentials['password'],
        ];

        if (! Auth::attempt($attemptCredentials, $remember)) {
            if ($existing) {
                $this->security->recordFailedAttempt($existing);
            }

            throw ValidationException::withMessages([
                $inputKey => __('auth.failed'),
            ]);
        }

        $user = Auth::user();

        if ($user->isBanned()) {
            Auth::logout();
            $request->session()->invalidate();

            throw ValidationException::withMessages([
                $inputKey => __('auth.suspended'),
            ]);
        }

        if (! $user->hasPermission('admin.access')) {
            Auth::logout();
            $request->session()->invalidate();

            throw ValidationException::withMessages([
                $inputKey => __('auth.no_admin_access'),
            ]);
        }

        $request->session()->regenerate();

        if ($user->hasTwoFactorEnabled()) {
            $request->session()->put('2fa_user_id', $user->id);
            $request->session()->put('2fa_admin_login', true);
            $request->session()->put('2fa_remember', $remember);
            Auth::logout();

            return redirect()->route('auth.2fa.challenge');
        }

        $this->security->recordLogin($user, $request);

        return redirect()->intended(route('admin.dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }
}
