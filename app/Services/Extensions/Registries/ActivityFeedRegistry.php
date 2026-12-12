<?php

namespace App\Services\Extensions\Registries;

use App\Models\User;
use Closure;

/**
 * Lets extensions contribute entries to the community activity feed on the home
 * sidebar. Each provider returns recent, pre-localized rows; the home controller
 * merges them with core activity, sorts by time and takes the newest.
 *
 *   $registry->activityFeed()->register(
 *       type: 'vote.confirmed',
 *       resolver: fn (int $limit) => Vote::with('user')->latest()->limit($limit)->get()
 *           ->map(fn ($v) => [
 *               'username' => $v->user?->username,
 *               'avatar'   => $v->user?->avatar,
 *               'text'     => trans('vote::messages.feed_voted'),
 *               'url'      => route('vote.index'),
 *               'at'       => $v->created_at,   // Carbon — used for sorting
 *           ])->all(),
 *   );
 *
 * A row is: ['username' => ?string, 'avatar' => ?string, 'text' => string,
 *            'url' => ?string, 'at' => \Carbon\CarbonInterface].
 */
class ActivityFeedRegistry
{
    /** @var array<int, array{type: string, resolver: Closure}> */
    private array $items = [];

    /** @var array<int, array{type: string, resolver: Closure}> */
    private array $userItems = [];

    /**
     * @param  string  $type  Feed row type tag
     * @param  Closure(int): array<int, array<string, mixed>>  $resolver  Returns recent rows
     */
    public function register(string $type, Closure $resolver): void
    {
        $this->items[] = ['type' => $type, 'resolver' => $resolver];
    }

    /**
     * Run every provider (up to $perProvider rows each) and return the merged,
     * type-tagged rows. A provider that throws is silently skipped. Sorting and
     * trimming are left to the caller, which merges these with core activity.
     *
     * @return array<int, array<string, mixed>>
     */
    public function collect(int $perProvider = 8): array
    {
        $rows = [];
        foreach ($this->items as $provider) {
            try {
                $result = ($provider['resolver'])($perProvider);
            } catch (\Throwable) {
                continue;
            }

            foreach ((is_array($result) ? $result : []) as $row) {
                $rows[] = ['type' => $provider['type'], ...$row];
            }
        }

        return $rows;
    }

    /** @return array<int, array{type: string, resolver: Closure}> */
    public function all(): array
    {
        return $this->items;
    }

    /**
     * What one user did inside the extension, for the Activity tab of the
     * admin user page (posts, votes, sign-ups...). Rows are
     * ['text' => string, 'url' => ?string, 'at' => CarbonInterface].
     *
     *   $registry->activityFeed()->forUser('vote.cast', fn (User $user, int $limit) =>
     *       Vote::where('user_id', $user->id)->latest()->limit($limit)->get()
     *           ->map(fn ($v) => ['text' => 'Voted', 'url' => null, 'at' => $v->created_at])->all());
     *
     * Payments need no provider: core lists them from its own ledger.
     *
     * @param  Closure(User, int): array<int, array<string, mixed>>  $resolver
     */
    public function forUser(string $type, Closure $resolver): void
    {
        $this->userItems[] = ['type' => $type, 'resolver' => $resolver];
    }

    /**
     * Every extension's rows for one user, type-tagged. A provider that throws
     * is skipped so one broken extension never blanks the tab.
     *
     * @return array<int, array<string, mixed>>
     */
    public function collectForUser(User $user, int $perProvider = 10): array
    {
        $rows = [];
        foreach ($this->userItems as $provider) {
            try {
                $result = ($provider['resolver'])($user, $perProvider);
            } catch (\Throwable $e) {
                report($e);

                continue;
            }
            foreach ((is_array($result) ? $result : []) as $row) {
                $rows[] = ['type' => $provider['type'], ...$row];
            }
        }

        return $rows;
    }
}
