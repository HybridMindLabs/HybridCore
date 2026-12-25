<?php

namespace App\Services;

use App\Models\PageView;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AnalyticsService
{
    /**
     * Detailed "who is online" — last 5 minutes.
     *
     * @return array{users: list<array{id: int, name: string, username: ?string, avatar: ?string}>, guests: int, bots: int}
     */
    public function whoIsOnline(): array
    {
        return Cache::remember('analytics.who_is_online', 30, fn () => $this->activeSince(now()->subMinutes(5)));
    }

    /**
     * Detailed "active last 24h".
     *
     * @return array{users: list<array{id: int, name: string, username: ?string, avatar: ?string}>, guests: int, bots: int}
     */
    public function activeToday(): array
    {
        return Cache::remember('analytics.active_today', 120, fn () => $this->activeSince(now()->subHours(24)));
    }

    /** @return array{users: list<array{id: int, name: string, username: ?string, avatar: ?string}>, guests: int, bots: int} */
    private function activeSince(Carbon $since): array
    {
        $counts = DB::table('page_views')
            ->where('created_at', '>=', $since)
            ->selectRaw(
                'COUNT(DISTINCT CASE WHEN is_bot = 0 AND user_id IS NULL THEN session_id END) AS guests, '
                .'COUNT(DISTINCT CASE WHEN is_bot = 1 THEN session_id END) AS bots'
            )
            ->first();

        $userIds = DB::table('page_views')
            ->where('created_at', '>=', $since)
            ->where('is_bot', false)
            ->whereNotNull('user_id')
            ->distinct()
            ->pluck('user_id');

        $users = $userIds->isEmpty()
            ? []
            : User::whereIn('id', $userIds)
                ->get(['id', 'name', 'username', 'avatar'])
                ->map(static fn (User $u): array => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'username' => $u->username,
                    'avatar' => $u->avatar,
                ])
                ->values()
                ->all();

        return [
            'users' => $users,
            'guests' => (int) ($counts?->guests ?? 0),
            'bots' => (int) ($counts?->bots ?? 0),
        ];
    }

    /** Visitors online in the last 5 minutes (non-bot unique sessions). */
    public function onlineNow(): int
    {
        return Cache::remember('analytics.online_now', 60, fn () => PageView::where('is_bot', false)
            ->where('created_at', '>=', now()->subMinutes(5))
            ->distinct('session_id')
            ->count('session_id'));
    }

    /**
     * Summary stats for a given date (defaults to today).
     *
     * @return array{total: int, bots: int, humans: int, unique: int, registered: int}
     */
    public function daySummary(?Carbon $date = null): array
    {
        $date ??= today();
        $start = $date->copy()->startOfDay();
        $end = $date->copy()->endOfDay();

        return Cache::remember("analytics.day.{$date->toDateString()}", 120, function () use ($start, $end) {
            $agg = DB::table('page_views')
                ->whereBetween('created_at', [$start, $end])
                ->selectRaw(
                    'COUNT(*) AS total, '
                    .'SUM(CASE WHEN is_bot = 1 THEN 1 ELSE 0 END) AS bots, '
                    .'COUNT(DISTINCT CASE WHEN is_bot = 0 THEN session_id END) AS unique_sessions, '
                    .'COUNT(DISTINCT CASE WHEN is_bot = 0 AND user_id IS NOT NULL THEN user_id END) AS registered'
                )
                ->first();

            $total = (int) ($agg?->total ?? 0);
            $bots = (int) ($agg?->bots ?? 0);

            return [
                'total' => $total,
                'bots' => $bots,
                'humans' => $total - $bots,
                'unique' => (int) ($agg?->unique_sessions ?? 0),
                'registered' => (int) ($agg?->registered ?? 0),
            ];
        });
    }

    /**
     * Daily visit totals for the last N days (humans only).
     *
     * @return list<array{date: string, total: int, unique: int, bots: int}>
     */
    public function dailyChart(int $days = 30): array
    {
        return Cache::remember("analytics.chart.{$days}", 300, function () use ($days) {
            $rows = PageView::select(
                DB::raw('DATE(created_at) as date'),
                DB::raw('COUNT(*) as total'),
                DB::raw('COUNT(DISTINCT session_id) as unique_sessions'),
                DB::raw('SUM(is_bot) as bots')
            )
                ->where('created_at', '>=', now()->subDays($days - 1)->startOfDay())
                ->groupBy('date')
                ->orderBy('date')
                ->toBase()
                ->get()
                ->keyBy('date');

            $result = [];
            for ($i = $days - 1; $i >= 0; $i--) {
                $d = today()->subDays($i)->toDateString();
                $row = $rows[$d] ?? null;
                $result[] = [
                    'date' => $d,
                    'total' => (int) ($row?->total ?? 0),
                    'unique' => (int) ($row?->unique_sessions ?? 0),
                    'bots' => (int) ($row?->bots ?? 0),
                ];
            }

            return $result;
        });
    }

    /**
     * Top N pages by human views today.
     *
     * @return array<int, array<string, mixed>>
     */
    public function topPages(int $limit = 10, ?Carbon $date = null): array
    {
        $date ??= today();

        return Cache::remember("analytics.top_pages.{$date->toDateString()}", 120, function () use ($limit, $date) {
            return PageView::select('path', DB::raw('COUNT(*) as views'))
                ->where('is_bot', false)
                ->whereBetween('created_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
                ->groupBy('path')
                ->orderByDesc('views')
                ->limit($limit)
                ->get()
                ->toArray();
        });
    }

    /**
     * Device breakdown for today (humans only).
     *
     * @return array<string, int>
     */
    public function deviceBreakdown(?Carbon $date = null): array
    {
        $date ??= today();

        return Cache::remember("analytics.devices.{$date->toDateString()}", 120, function () use ($date) {
            return PageView::select('device_type', DB::raw('COUNT(*) as count'))
                ->where('is_bot', false)
                ->whereBetween('created_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
                ->groupBy('device_type')
                ->pluck('count', 'device_type')
                ->toArray();
        });
    }

    /** Delete rows older than $days days in bounded batches. Called by scheduler. */
    public function prune(int $days = 90): int
    {
        $cutoff = now()->subDays($days);
        $total = 0;

        do {
            $deleted = PageView::where('created_at', '<', $cutoff)->limit(5000)->delete();
            $total += $deleted;
        } while ($deleted === 5000);

        return $total;
    }
}
