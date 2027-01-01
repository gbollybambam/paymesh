<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $public_id
 * @property int $merchant_id
 * @property int $created_by
 * @property string $name
 * @property string $key_type
 * @property bool $livemode
 * @property string $lookup_prefix
 * @property string $last_four
 * @property string $secret_hash
 * @property string $pepper_version
 * @property array<int, string> $scopes
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $created_at
 */
#[Fillable([
    'public_id',
    'merchant_id',
    'created_by',
    'name',
    'key_type',
    'livemode',
    'lookup_prefix',
    'last_four',
    'secret_hash',
    'pepper_version',
    'scopes',
    'last_used_at',
    'expires_at',
    'revoked_at',
])]
class ApiKey extends Model
{
    /**
     * @return BelongsTo<Merchant, $this>
     */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @param  Builder<ApiKey>  $query
     * @return Builder<ApiKey>
     */
    public function scopeForMerchant(Builder $query, Merchant $merchant): Builder
    {
        return $query->where('merchant_id', $merchant->getKey());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'livemode' => 'boolean',
            'scopes' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
