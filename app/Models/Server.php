<?php

namespace App\Models;

use App\Traits\LogsActivity;
use Database\Factories\ServerFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Laravel\Scout\Searchable;

/**
 * @property int $id
 * @property int $game_id
 * @property string $ip
 * @property int $port
 * @property int|null $query_port
 * @property string|null $name
 * @property string|null $country_code
 * @property array<array-key, mixed>|null $tags
 * @property bool $is_active
 * @property bool $is_visible
 * @property string|null $display_address
 * @property int|null $added_by
 * @property Carbon|null $last_queried_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string|null $bridge_token_hash
 * @property bool $bridge_enabled
 * @property Carbon|null $bridge_last_seen_at
 * @property-read User|null $addedBy
 * @property-read Collection<int, ServerCommand> $bridgeCommands
 * @property-read int|null $bridge_commands_count
 * @property-read int|null $pending_command_count
 * @property-read Collection<int, ServerConnectionClick> $connectionClicks
 * @property-read int|null $connection_clicks_count
 * @property-read Collection<int, User> $favouritedBy
 * @property-read int|null $favourited_by_count
 * @property-read Game $game
 * @property-read string $address
 * @property-read float|null $average_rating
 * @property-read ServerSnapshot|null $cached_snapshot
 * @property-read bool $is_online
 * @property-read ServerSnapshot|null $latestSnapshot
 * @property-read Collection<int, ServerReview> $serverReviews
 * @property-read int|null $server_reviews_count
 * @property-read Collection<int, ServerSnapshot> $snapshots
 * @property-read int|null $snapshots_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server active()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server visible()
 * @method static \Database\Factories\ServerFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereAddedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereBridgeEnabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereBridgeLastSeenAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereBridgeTokenHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereCountryCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereGameId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereIp($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereLastQueriedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server wherePort($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereQueryPort($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereTags($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Server whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class Server extends Model
{
    /** @use HasFactory<ServerFactory> */
    use HasFactory, LogsActivity;

    use Searchable;

    /** @return array<string, mixed> */
    public function toSearchableArray(): array
    {
        return [
            'name' => $this->name,
            'ip' => $this->ip,
            'tags' => implode(' ', $this->tags ?? []),
        ];
    }

    public function shouldBeSearchable(): bool
    {
        return (bool) $this->is_active && (bool) $this->is_visible;
    }

    protected $fillable = [
        'game_id', 'ip', 'port', 'query_port', 'name', 'country_code',
        'tags', 'is_active', 'is_visible', 'display_address', 'added_by', 'last_queried_at',
    ];

    // bridge_token_hash is intentionally NOT fillable — it is only ever set
    // via BridgeService::issueToken()/revokeToken() (forceFill).
    protected $casts = [
        'tags' => 'array',
        'is_active' => 'boolean',
        'is_visible' => 'boolean',
        'port' => 'integer',
        'query_port' => 'integer',
        'last_queried_at' => 'datetime',
        'bridge_enabled' => 'boolean',
        'bridge_last_seen_at' => 'datetime',
    ];

    /** Hide the token hash from any serialized output. */
    protected $hidden = ['bridge_token_hash'];

    /** @return HasMany<ServerCommand, $this> */
    public function bridgeCommands(): HasMany
    {
        return $this->hasMany(ServerCommand::class);
    }

    /** @return BelongsTo<Game, $this> */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /** @return BelongsTo<User, $this> */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    /** @return HasMany<ServerSnapshot, $this> */
    public function snapshots(): HasMany
    {
        return $this->hasMany(ServerSnapshot::class);
    }

    /** @return HasOne<ServerSnapshot, $this> */
    public function latestSnapshot(): HasOne
    {
        return $this->hasOne(ServerSnapshot::class)->latestOfMany('recorded_at');
    }

    /** @return BelongsToMany<User, $this> */
    public function favouritedBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'server_favourites')->withPivot('created_at');
    }

    /** @return HasMany<ServerConnectionClick, $this> */
    public function connectionClicks(): HasMany
    {
        return $this->hasMany(ServerConnectionClick::class);
    }

    /** @return HasMany<ServerReview, $this> */
    public function serverReviews(): HasMany
    {
        return $this->hasMany(ServerReview::class);
    }

    public function getAddressAttribute(): string
    {
        return $this->display_address ?: "{$this->ip}:{$this->port}";
    }

    public function getAverageRatingAttribute(): ?float
    {
        $avg = $this->serverReviews()->avg('rating');

        return $avg ? round((float) $avg, 1) : null;
    }

    public function getIsOnlineAttribute(): bool
    {
        return $this->latestSnapshot?->is_online ?? false;
    }

    /**
     * Determines whether this server should be queried in the current sweep.
     * Online servers and newly added servers are always queried.
     * Persistently offline servers (down > 15m) are backed off to every 10m
     * to prevent wasting socket descriptors and worker time on dead hosts.
     */
    public function shouldQueryNow(): bool
    {
        $latest = $this->relationLoaded('latestSnapshot')
            ? $this->latestSnapshot
            : $this->latestSnapshot()->first();

        if (! $latest || $latest->is_online) {
            return true;
        }

        // Keep probing recent offline servers every cycle so recovery is quick.
        // Only query firstOfflineSnapshot when the server has never been online.
        /** @var ServerSnapshot|null $lastOnlineSnapshot */
        $lastOnlineSnapshot = $this->snapshots()
            ->where('is_online', true)
            ->latest('recorded_at')
            ->first(['recorded_at']);

        $wentOfflineAt = $lastOnlineSnapshot?->recorded_at;

        if ($wentOfflineAt === null) {
            /** @var ServerSnapshot|null $firstOfflineSnapshot */
            $firstOfflineSnapshot = $this->snapshots()
                ->where('is_online', false)
                ->oldest('recorded_at')
                ->first(['recorded_at']);

            $wentOfflineAt = $firstOfflineSnapshot?->recorded_at
                ?? $this->created_at
                ?? now();
        }

        if ($wentOfflineAt->diffInMinutes(now()) < 15) {
            return true;
        }

        // For servers that have been dead longer, query every 10 minutes.
        return $latest->recorded_at->diffInMinutes(now()) >= 10;
    }

    public function getCachedSnapshotAttribute(): ?ServerSnapshot
    {
        // Caching a raw Eloquent model here collides with
        // config('cache.serializable_classes') = false — a hardening
        // setting that blocks unserialize() from reconstructing ANY object
        // (gadget-chain protection if APP_KEY ever leaks), so every cache
        // hit came back as __PHP_Incomplete_Class instead of a
        // ServerSnapshot. Cache the plain attribute array instead — arrays
        // need no class reconstruction — and rehydrate a real model from it
        // on every read.
        $attributes = Cache::remember(
            'server.snapshot.'.$this->id,
            60,
            fn () => $this->latestSnapshot?->getAttributes(),
        );

        if ($attributes === null) {
            return null;
        }

        return (new ServerSnapshot)->setRawAttributes($attributes, true);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('is_visible', true);
    }

    /** @return array<int, string> */
    protected static function getActivityLogIgnoredAttributes(): array
    {
        return ['last_queried_at', 'bridge_last_seen_at', 'bridge_token_hash'];
    }

    protected static function getActivityLogIdentifier(Model $model): string
    {
        return (string) ($model->getAttribute('name') ?? $model->getAttribute('ip').':'.$model->getAttribute('port'));
    }
}
