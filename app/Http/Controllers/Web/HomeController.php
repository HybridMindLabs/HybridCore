<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Game;
use App\Models\Message;
use App\Models\NewsArticle;
use App\Models\NewsComment;
use App\Models\Server;
use App\Models\ServerReview;
use App\Models\User;
use App\Models\UserAchievement;
use App\Services\AnalyticsService;
use App\Services\Extensions\Registries\ActivityFeedRegistry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    public function index(): Response
    {
        // Snapshot data only changes when the query scheduler runs (~2 min),
        // so the whole server/game overview is shared across visitors for
        // 60s. Per-user favourites are overlaid after the cache read.
        $overview = Cache::remember('home.overview', 60, function () {
            $games = Game::active()
                ->with(['activeServers' => fn ($q) => $q->where('is_visible', true)->with('latestSnapshot')])
                ->orderBy('sort_order')
                ->get();

            $gamesById = $games->keyBy('id');

            $servers = $games->flatMap->activeServers
                ->sortByDesc(fn (Server $s) => ($s->latestSnapshot?->is_online ?? false)
                    ? ($s->latestSnapshot->players_online ?? 0)
                    : -1
                )
                ->map(function (Server $s) use ($gamesById): array {
                    $game = $gamesById->get($s->game_id);
                    $gameSlug = $game?->slug ?? '';

                    return [
                        'id' => $s->id,
                        'name' => $s->name ?? $s->latestSnapshot?->name ?? $s->address,
                        'address' => $s->address,
                        'game_slug' => $gameSlug,
                        'game_name' => $game?->name ?? '',
                        'game_id' => $s->game_id,
                        'tags' => $s->tags ?? [],
                        'is_online' => (bool) ($s->latestSnapshot?->is_online ?? false),
                        'map' => $s->latestSnapshot?->map ?? '—',
                        'map_image' => Game::mapImageUrl($gameSlug, $s->latestSnapshot?->map),
                        'row_image' => Game::rowImageUrl($gameSlug, $s->latestSnapshot?->map),
                        'players' => $s->latestSnapshot?->players_online ?? 0,
                        'max_players' => $s->latestSnapshot?->players_max ?? 0,
                        'ping' => $s->latestSnapshot?->ping ?? 0,
                        'show_route' => route('servers.show', [$gameSlug, $s->ip, $s->port]),
                        'connect_route' => route('servers.connect', [$gameSlug, $s->ip, $s->port]),
                    ];
                })
                ->values();

            $gameStats = $games->map(fn (Game $g) => [
                'slug' => $g->slug,
                'name' => $g->name,
                'players' => $g->activeServers->sum(
                    fn ($s) => ($s->latestSnapshot?->is_online ?? false) ? ($s->latestSnapshot->players_online ?? 0) : 0
                ),
                'max_players' => $g->activeServers->sum(
                    fn ($s) => ($s->latestSnapshot?->is_online ?? false) ? ($s->latestSnapshot->players_max ?? 0) : 0
                ),
            ]);

            return [
                'games' => $games->map(fn (Game $g) => ['id' => $g->id, 'slug' => $g->slug, 'name' => $g->name])->values()->all(),
                'servers' => $servers->all(),
                'gameStats' => $gameStats->values()->all(),
                'totalPlayers' => $gameStats->sum('players'),
                'totalMaxPlayers' => $games->flatMap->activeServers->sum(fn ($s) => $s->latestSnapshot?->players_max ?? 0),
                'gamesCount' => $games->count(),
            ];
        });

        $favouriteIds = auth()->check()
            ? auth()->user()->favouriteServers()->pluck('servers.id')->flip()
            : collect();

        $servers = collect($overview['servers'])->map(fn (array $s) => [
            ...$s,
            'is_favourited' => isset($favouriteIds[$s['id']]),
        ]);

        $latestNews = [];
        if (Schema::hasTable('news_articles')) {
            $latestNews = NewsArticle::published()
                ->select(['id', 'title', 'slug', 'excerpt', 'featured_image', 'category_id', 'author_id', 'reading_time', 'views', 'published_at'])
                ->with(['category:id,name,slug,color', 'author:id,name'])
                ->orderByDesc('published_at')
                ->limit(5)
                ->get()
                ->map(fn (NewsArticle $a) => [
                    'id' => $a->id,
                    'title' => $a->title,
                    'slug' => $a->slug,
                    'excerpt' => $a->excerpt,
                    'featured_image_url' => $a->featured_image_url,
                    'reading_time' => $a->reading_time,
                    'views' => $a->views,
                    'published_at' => $a->published_at?->diffForHumans(),
                    'category' => $a->category?->only(['id', 'name', 'slug', 'color']),
                    'author' => $a->author?->only(['id', 'name']),
                ])
                ->values()
                ->toArray();
        }

        return Inertia::render('Web/Home', [
            'servers' => $servers,
            'games' => $overview['games'],
            'gameStats' => $overview['gameStats'],
            'totalPlayers' => $overview['totalPlayers'],
            'maxPlayers' => max($overview['totalMaxPlayers'], 1),
            'stats' => [
                'games' => $overview['gamesCount'],
                'servers' => $servers->count(),
                'members' => User::count(),
                'online_servers' => $servers->filter(fn ($s) => $s['is_online'])->count(),
            ],
            'latestNews' => $latestNews,
            'whoIsOnline' => Schema::hasTable('page_views') ? app(AnalyticsService::class)->whoIsOnline() : null,
            'activeToday' => Schema::hasTable('page_views') ? app(AnalyticsService::class)->activeToday() : null,
            'viewer' => $this->viewerSummary(),
            'communityActivity' => $this->communityActivity(),
            'preferredGameSlugs' => auth()->check()
                ? auth()->user()->preferredGames()->pluck('slug')
                : [],
            'recentMembers' => $this->recentMembers(),
        ]);
    }

    /**
     * Newest registered members, for the "new faces" strip in the right
     * column — cached alongside the rest of the shared homepage data.
     *
     * @return array<int, array{id: int, username: ?string, name: string, avatar: ?string, joined_at: string}>
     */
    private function recentMembers(): array
    {
        return Cache::remember('home.recent_members', 60, function () {
            return User::whereNull('banned_at')
                ->latest()
                ->limit(8)
                ->get()
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'username' => $u->username,
                    'name' => $u->name,
                    'avatar' => $u->avatar,
                    'joined_at' => $u->created_at->diffForHumans(),
                ])
                ->values()
                ->all();
        });
    }

    /**
     * Latest community-wide activity (reviews, comments, badges) for the
     * sidebar feed. Same for all visitors — cached for a minute.
     *
     * @return array<int, array{type: string, username: string|null, avatar: string|null, label: string, at: string, url: string|null}>
     */
    private function communityActivity(): array
    {
        return Cache::remember('home.community_activity', 60, function () {
            $items = collect();

            if (Schema::hasTable('server_reviews')) {
                ServerReview::with(['user', 'server.game'])->latest()->limit(8)->get()
                    ->each(function ($review) use ($items) {
                        $items->push([
                            'type' => 'review',
                            'username' => $review->user->username,
                            'avatar' => $review->user->avatar,
                            'params' => ['name' => $review->server->name, 'rating' => $review->rating],
                            'at' => $review->created_at,
                            'url' => route('servers.show', [$review->server->game->slug, $review->server->ip, $review->server->port]),
                        ]);
                    });
            }

            if (Schema::hasTable('news_comments')) {
                NewsComment::with(['user:id,username,avatar', 'article:id,title,slug'])->latest()->limit(8)->get()
                    ->each(function ($comment) use ($items) {
                        $items->push([
                            'type' => 'comment',
                            'username' => $comment->user?->username,
                            'avatar' => $comment->user?->avatar,
                            'params' => ['title' => Str::limit($comment->article?->title ?? '—', 40)],
                            'at' => $comment->created_at,
                            'url' => $comment->article ? route('news.show', $comment->article->slug) : null,
                        ]);
                    });
            }

            if (Schema::hasTable('user_achievements')) {
                UserAchievement::with('user')->latest('awarded_at')->limit(8)->get()
                    ->each(function ($achievement) use ($items) {
                        $items->push([
                            'type' => 'badge',
                            'username' => $achievement->user?->username,
                            'avatar' => $achievement->user?->avatar,
                            'params' => ['badge_slug' => $achievement->slug],
                            'at' => $achievement->awarded_at,
                            'url' => $achievement->user?->username ? route('profile.show', $achievement->user->username) : null,
                        ]);
                    });
            }

            // Extension-contributed activity (pre-localized `text` per row).
            foreach (app(ActivityFeedRegistry::class)->collect(8) as $row) {
                $items->push([
                    'type' => $row['type'],
                    'username' => $row['username'] ?? null,
                    'avatar' => $row['avatar'] ?? null,
                    'text' => $row['text'] ?? '',
                    'params' => [],
                    'at' => $row['at'] ?? null,
                    'url' => $row['url'] ?? null,
                ]);
            }

            return $items
                ->filter(fn ($i) => $i['at'] !== null && $i['username'] !== null)
                ->sortByDesc('at')
                ->take(8)
                ->map(fn ($i) => [...$i, 'at' => $i['at']->diffForHumans(null, true, true)])
                ->values()
                ->all();
        });
    }

    /**
     * Extra profile-card data for the logged-in sidebar (banner, primary
     * role, badges) — kept out of the globally-shared auth.user prop since
     * it's only needed on the homepage, not on every page load.
     *
     * @return array{banner: ?string, role: ?array{name: string, color: string}, achievements: Collection<int, string>, joined_at: ?string, unread_messages: int, unread_notifications: int}|null
     */
    private function viewerSummary(): ?array
    {
        $user = auth()->user();

        if (! $user) {
            return null;
        }

        $user->loadMissing(['roles' => fn ($q) => $q->wherePivot('is_primary', true), 'achievements']);
        $role = $user->roles->first();

        return [
            'banner' => $user->banner,
            'role' => $role ? ['name' => $role->name, 'color' => $role->color] : null,
            'achievements' => $user->achievements->pluck('slug'),
            'joined_at' => $user->created_at?->format('M Y'),
            // Surfaced on the sidebar so the two things a returning member most
            // often checks are one glance away.
            'unread_messages' => $this->unreadMessages($user),
            'unread_notifications' => Schema::hasTable('notifications')
                ? $user->unreadNotifications()->count()
                : 0,
        ];
    }

    /** Messages sent to the user, in their own conversations, still unread. */
    private function unreadMessages(User $user): int
    {
        if (! Schema::hasTable('conversations') || ! Schema::hasTable('messages')) {
            return 0;
        }

        $conversationIds = Conversation::query()
            ->where('participant_1_id', $user->id)
            ->orWhere('participant_2_id', $user->id)
            ->pluck('id')
            ->all();

        if ($conversationIds === []) {
            return 0;
        }

        return Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('sender_id', '!=', $user->id)
            ->whereNull('read_at')
            ->count();
    }
}
