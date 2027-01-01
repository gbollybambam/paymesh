<?php

declare(strict_types=1);

namespace App\Services\ApiKeys;

use App\Exceptions\InvalidApiCursor;
use App\Exceptions\MerchantOperationConflict;
use App\Exceptions\TenantAccessNotFound;
use App\Models\ApiKey;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;

class ApiKeyService
{
    /**
     * @param  array{name: string, livemode: bool, key_type: string, scopes: list<string>}  $payload
     * @return array{api_key: ApiKey, secret: string}
     */
    public function create(User $actor, Merchant $merchant, array $payload): array
    {
        return DB::transaction(function () use ($actor, $merchant, $payload): array {
            $lockedMerchant = $this->lockMerchant($merchant);
            Gate::forUser($actor)->authorize('manageApiKeys', $lockedMerchant);

            return $this->mint(
                $actor,
                $lockedMerchant,
                $payload['name'],
                $payload['key_type'],
                $payload['livemode'],
                $payload['scopes'],
            );
        });
    }

    /**
     * @return array{api_key: ApiKey, secret: string}
     */
    public function rotate(User $actor, Merchant $merchant, ApiKey $apiKey, bool $immediate): array
    {
        return DB::transaction(function () use ($actor, $merchant, $apiKey, $immediate): array {
            $lockedMerchant = $this->lockMerchant($merchant);
            Gate::forUser($actor)->authorize('manageApiKeys', $lockedMerchant);
            $lockedKey = ApiKey::query()
                ->forMerchant($lockedMerchant)
                ->whereKey($apiKey->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedKey === null) {
                throw new TenantAccessNotFound($merchant->public_id, 'api_key_rotate');
            }

            if ($lockedKey->revoked_at !== null
                || ($lockedKey->expires_at !== null && $lockedKey->expires_at->lessThanOrEqualTo(now()))) {
                throw new MerchantOperationConflict(
                    'api_key_not_active',
                    'Only an active API key can be rotated.',
                );
            }

            if ($immediate) {
                $lockedKey->forceFill(['revoked_at' => now()])->save();
            } else {
                $graceExpiry = now()->addHours(24);
                if ($lockedKey->expires_at === null || $lockedKey->expires_at->greaterThan($graceExpiry)) {
                    $lockedKey->forceFill(['expires_at' => $graceExpiry])->save();
                }
            }

            return $this->mint(
                $actor,
                $lockedMerchant,
                $lockedKey->name,
                $lockedKey->key_type,
                $lockedKey->livemode,
                array_values($lockedKey->scopes),
            );
        });
    }

    public function revoke(User $actor, Merchant $merchant, ApiKey $apiKey): ApiKey
    {
        return DB::transaction(function () use ($actor, $merchant, $apiKey): ApiKey {
            $lockedMerchant = $this->lockMerchant($merchant);
            Gate::forUser($actor)->authorize('manageApiKeys', $lockedMerchant);
            $lockedKey = ApiKey::query()
                ->forMerchant($lockedMerchant)
                ->whereKey($apiKey->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedKey === null) {
                throw new TenantAccessNotFound($merchant->public_id, 'api_key_revoke');
            }

            if ($lockedKey->revoked_at === null) {
                $lockedKey->forceFill(['revoked_at' => now()])->save();
            }

            return $lockedKey;
        });
    }

    public function resolve(Merchant $merchant, string $publicId): ApiKey
    {
        $apiKey = ApiKey::query()
            ->forMerchant($merchant)
            ->where('public_id', $publicId)
            ->first();

        if ($apiKey === null) {
            throw new TenantAccessNotFound($merchant->public_id, 'api_key_access');
        }

        return $apiKey;
    }

    /**
     * @return array{keys: Collection<int, ApiKey>, has_more: bool}
     */
    public function list(
        Merchant $merchant,
        int $limit,
        ?string $startingAfter,
        ?string $endingBefore,
    ): array {
        /** @var Builder<ApiKey> $query */
        $query = ApiKey::query()->forMerchant($merchant);
        $cursorId = $startingAfter ?? $endingBefore;
        $ascending = $endingBefore !== null;

        if ($cursorId !== null) {
            $param = $startingAfter !== null ? 'starting_after' : 'ending_before';
            $cursor = (clone $query)->where('public_id', $cursorId)->first(['id', 'created_at']);

            if ($cursor === null || $cursor->created_at === null) {
                throw new InvalidApiCursor($param);
            }

            $cursorCreatedAt = $cursor->created_at;
            $cursorInternalId = (int) $cursor->getKey();
            $operator = $ascending ? '>' : '<';
            $query->where(static function (Builder $builder) use (
                $cursorCreatedAt,
                $cursorInternalId,
                $operator,
            ): void {
                $builder->where('created_at', $operator, $cursorCreatedAt)
                    ->orWhere(static function (Builder $tieBreaker) use (
                        $cursorCreatedAt,
                        $cursorInternalId,
                        $operator,
                    ): void {
                        $tieBreaker->where('created_at', '=', $cursorCreatedAt)
                            ->where('id', $operator, $cursorInternalId);
                    });
            });
        }

        $direction = $ascending ? 'asc' : 'desc';
        $keys = $query
            ->orderBy('created_at', $direction)
            ->orderBy('id', $direction)
            ->limit($limit + 1)
            ->get();
        $hasMore = $keys->count() > $limit;
        $keys = $keys->take($limit)->values();

        if ($ascending) {
            $keys = $keys->reverse()->values();
        }

        return ['keys' => $keys, 'has_more' => $hasMore];
    }

    public function findBySecret(string $secret): ?ApiKey
    {
        $lookupPrefix = $this->lookupPrefix($secret);
        if ($lookupPrefix === null || strlen($secret) <= strlen($lookupPrefix) + 4) {
            return null;
        }

        $lastFour = substr($secret, -4);
        $candidates = ApiKey::query()
            ->with('merchant')
            ->where('lookup_prefix', $lookupPrefix)
            ->where('last_four', $lastFour)
            ->orderBy('id')
            ->get();
        $matchedKey = null;

        foreach ($candidates as $candidate) {
            $peppers = config('api_keys.peppers');
            $pepper = is_array($peppers) ? ($peppers[$candidate->pepper_version] ?? null) : null;

            if (! is_string($pepper) || $pepper === '') {
                Log::error('api_key.pepper_version_missing', [
                    'key_public_id' => $candidate->public_id,
                    'pepper_version' => $candidate->pepper_version,
                ]);

                continue;
            }

            $expectedHash = hash_hmac('sha256', $secret, $pepper);
            $matches = hash_equals($candidate->secret_hash, $expectedHash);

            if ($matches && $matchedKey === null) {
                $matchedKey = $candidate;
            }
        }

        return $matchedKey;
    }

    public function recordUse(ApiKey $apiKey): void
    {
        $cacheKey = 'api-key-last-used:'.$apiKey->public_id;

        if (! Cache::add($cacheKey, true, now()->addMinute())) {
            return;
        }

        DB::table('api_keys')
            ->where('id', $apiKey->getKey())
            ->update([
                'last_used_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function lockMerchant(Merchant $merchant): Merchant
    {
        return Merchant::query()
            ->whereKey($merchant->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @param  list<string>  $scopes
     * @return array{api_key: ApiKey, secret: string}
     */
    private function mint(
        User $actor,
        Merchant $merchant,
        string $name,
        string $keyType,
        bool $livemode,
        array $scopes,
    ): array {
        $prefix = $this->prefixFor($keyType, $livemode);
        $random = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $secret = $prefix.$random;
        $pepperVersion = $this->currentPepperVersion();
        $pepper = $this->pepper($pepperVersion);
        $apiKey = ApiKey::query()->create([
            'public_id' => 'key_'.Str::random(32),
            'merchant_id' => $merchant->getKey(),
            'created_by' => $actor->getKey(),
            'name' => $name,
            'key_type' => $keyType,
            'livemode' => $livemode,
            'lookup_prefix' => $prefix,
            'last_four' => substr($secret, -4),
            'secret_hash' => hash_hmac('sha256', $secret, $pepper),
            'pepper_version' => $pepperVersion,
            'scopes' => $scopes,
        ]);

        return ['api_key' => $apiKey, 'secret' => $secret];
    }

    private function prefixFor(string $keyType, bool $livemode): string
    {
        $typePrefix = $keyType === 'restricted' ? 'rk' : 'sk';
        $modePrefix = $livemode ? 'live' : 'test';

        return $typePrefix.'_'.$modePrefix.'_';
    }

    private function lookupPrefix(string $secret): ?string
    {
        foreach (['sk_test_', 'sk_live_', 'rk_test_', 'rk_live_'] as $prefix) {
            if (str_starts_with($secret, $prefix)) {
                return $prefix;
            }
        }

        return null;
    }

    private function currentPepperVersion(): string
    {
        $version = config('api_keys.current_pepper_version');

        if (! is_string($version) || $version === '') {
            throw new LogicException('The current API key pepper version is not configured.');
        }

        return $version;
    }

    private function pepper(string $version): string
    {
        $peppers = config('api_keys.peppers');
        $pepper = is_array($peppers) ? ($peppers[$version] ?? null) : null;

        if (! is_string($pepper) || $pepper === '') {
            throw new LogicException('An API key pepper version is not configured.');
        }

        return $pepper;
    }
}
