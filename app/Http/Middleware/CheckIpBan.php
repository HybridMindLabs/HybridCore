<?php

namespace App\Http\Middleware;

use App\Models\IpBan;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

class CheckIpBan
{
    public const CACHE_KEY = 'security.active_ip_bans';

    public static function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public function handle(Request $request, Closure $next): mixed
    {
        if (! $this->isExemptAdminSession($request)) {
            try {
                $ip = $request->ip();
                if ($ip !== null) {
                    $ban = $this->findActiveBan($ip);
                    if ($ban !== null) {
                        if ($request->expectsJson() || $request->is('api/*')) {
                            return response()->json([
                                'message' => 'Your IP address is banned.',
                                'reason' => $ban['reason'],
                            ], 403);
                        }

                        return $request->header('X-Inertia')
                            ? Inertia::location(url('/'))
                            : response()->view('errors.ip-banned', ['reason' => $ban['reason']], 403);
                    }
                }
            } catch (QueryException) {
                // table may not exist yet (installer / fresh migration)
            }
        }

        return $next($request);
    }

    /** @return array{ip: string, reason: ?string}|null */
    private function findActiveBan(string $ip): ?array
    {
        /** @var list<array{ip: string, reason: ?string}> $bans */
        $bans = Cache::remember(self::CACHE_KEY, 300, static function (): array {
            return IpBan::active()
                ->get(['ip', 'reason'])
                ->map(static fn (IpBan $b): array => ['ip' => $b->ip, 'reason' => $b->reason])
                ->all();
        });

        foreach ($bans as $ban) {
            if (str_contains($ban['ip'], '/') ? $this->ipInCidr($ip, $ban['ip']) : $ban['ip'] === $ip) {
                return $ban;
            }
        }

        return null;
    }

    /**
     * Only an already-signed-in admin skips the ban check — so one admin
     * getting banned alongside their IP range (office NAT, VPN exit) doesn't
     * lock out the rest of the staff mid-session. Anonymous requests,
     * including /admin/login itself, are never exempt: without this, a
     * banned IP could still hit the (throttled) admin login freely.
     */
    private function isExemptAdminSession(Request $request): bool
    {
        return $request->is('admin*') && $request->user()?->is_admin === true;
    }

    private function ipInCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bitsStr] = explode('/', $cidr, 2);
        if (! ctype_digit($bitsStr)) {
            return false;
        }

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        $bits = (int) $bitsStr;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        $remBits = $bits % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        if ($remBits > 0) {
            $mask = (0xFF << (8 - $remBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }
}
