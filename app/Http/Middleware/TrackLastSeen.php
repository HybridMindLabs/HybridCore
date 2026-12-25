<?php

namespace App\Http\Middleware;

use App\Events\UserOnlineStatusChanged;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class TrackLastSeen
{
    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);

        if (Auth::check()) {
            $user = Auth::user();
            if (! $user->last_seen_at || $user->last_seen_at->lt(now()->subMinutes(2))) {
                $wasOffline = ! $user->last_seen_at || $user->last_seen_at->lt(now()->subMinutes(5));

                app()->terminating(static function () use ($user, $wasOffline): void {
                    rescue(static function () use ($user, $wasOffline): void {
                        $user->forceFill(['last_seen_at' => now()])->saveQuietly();

                        if ($wasOffline) {
                            UserOnlineStatusChanged::dispatch($user->id, $user->username, true);
                        }
                    }, report: false);
                });
            }
        }

        return $response;
    }
}
