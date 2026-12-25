<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Terminates active web sessions and rejects API requests if a signed-in
 * user has been banned since their session or token was issued.
 */
class EnsureNotBanned
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->isBanned()) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => 'This account has been banned.'], 403);
            }

            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return redirect()->route('login')->with('error', __('auth.account_banned'));
        }

        return $next($request);
    }
}
