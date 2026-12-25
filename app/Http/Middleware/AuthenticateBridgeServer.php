<?php

namespace App\Http\Middleware;

use App\Services\Bridge\BridgeService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a game server calling the bridge API with its bearer token.
 * The resolved Server is attached to the request as "bridgeServer".
 */
class AuthenticateBridgeServer
{
    public function __construct(private readonly BridgeService $bridge) {}

    public function handle(Request $request, Closure $next): Response
    {
        $server = $this->bridge->resolveServer($request->bearerToken());

        if ($server === null) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        // Heartbeat — throttled to once per 30s so 2-second game-server polls
        // don't hammer the servers table with constant UPDATE writes.
        if ($server->bridge_last_seen_at === null || $server->bridge_last_seen_at->lt(now()->subSeconds(30))) {
            $server->forceFill(['bridge_last_seen_at' => now()])->saveQuietly();
        }

        $request->attributes->set('bridgeServer', $server);

        return $next($request);
    }
}
