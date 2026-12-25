<?php

namespace App\Models;

use App\Http\Middleware\CheckIpBan;
use App\Traits\LogsActivity;
use Database\Factories\IpBanFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ip
 * @property string|null $reason
 * @property int|null $banned_by
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $bannedBy
 *
 * @method static Builder<static>|IpBan active()
 * @method static \Database\Factories\IpBanFactory factory($count = null, $state = [])
 * @method static Builder<static>|IpBan newModelQuery()
 * @method static Builder<static>|IpBan newQuery()
 * @method static Builder<static>|IpBan query()
 * @method static Builder<static>|IpBan whereBannedBy($value)
 * @method static Builder<static>|IpBan whereCreatedAt($value)
 * @method static Builder<static>|IpBan whereExpiresAt($value)
 * @method static Builder<static>|IpBan whereId($value)
 * @method static Builder<static>|IpBan whereIp($value)
 * @method static Builder<static>|IpBan whereReason($value)
 * @method static Builder<static>|IpBan whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class IpBan extends Model
{
    /** @use HasFactory<IpBanFactory> */
    use HasFactory, LogsActivity;

    protected $fillable = ['ip', 'reason', 'banned_by', 'expires_at'];

    protected $casts = [
        'expires_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saved(static fn () => CheckIpBan::clearCache());
        static::deleted(static fn () => CheckIpBan::clearCache());
    }

    /** @return BelongsTo<User, $this> */
    public function bannedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'banned_by');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    protected static function getActivityLogEventPrefix(): string
    {
        return 'user.ip_ban';
    }

    protected static function getActivityLogIdentifier(Model $model): string
    {
        return (string) $model->getAttribute('ip');
    }
}
