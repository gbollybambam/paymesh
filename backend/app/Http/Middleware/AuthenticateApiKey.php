<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ApiKey;
use App\Services\ApiKeys\ApiKeyService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiKey
{
    public function __construct(private readonly ApiKeyService $apiKeys) {}

    public function handle(Request $request, Closure $next): Response
    {
        $limit = $this->failureLimit($request);
        $limiterKey = (string) $limit->key;

        if (RateLimiter::tooManyAttempts($limiterKey, $limit->maxAttempts)) {
            throw new ThrottleRequestsException(headers: [
                'Retry-After' => (string) RateLimiter::availableIn($limiterKey),
            ]);
        }

        $secret = $request->bearerToken();
        $apiKey = is_string($secret) && $secret !== ''
            ? $this->apiKeys->findBySecret($secret)
            : null;

        if ($apiKey === null) {
            $this->recordFailure(
                $request,
                null,
                $this->livemodeFromCredential($secret),
                'invalid_api_key',
                $limiterKey,
                $limit,
            );
            throw new AuthenticationException;
        }

        if ($apiKey->revoked_at !== null
            || ($apiKey->expires_at !== null && $apiKey->expires_at->lessThanOrEqualTo(now()))) {
            $this->recordFailure(
                $request,
                $apiKey,
                $apiKey->livemode,
                $apiKey->revoked_at !== null ? 'revoked_api_key' : 'expired_api_key',
                $limiterKey,
                $limit,
            );
            throw new AuthenticationException;
        }

        $requestedLivemode = $this->requestedLivemode($request);

        if ($requestedLivemode === null) {
            throw ValidationException::withMessages([
                'livemode' => ['A valid livemode context is required.'],
            ]);
        }

        if ($requestedLivemode !== $apiKey->livemode) {
            $this->recordFailure(
                $request,
                $apiKey,
                $apiKey->livemode,
                'livemode_mismatch',
                $limiterKey,
                $limit,
            );
            throw new AuthorizationException;
        }

        $request->attributes->set('api_key', $apiKey);
        $request->attributes->set('api_key_livemode', $apiKey->livemode);
        $request->attributes->set('api_key_merchant', $apiKey->merchant);
        $this->apiKeys->recordUse($apiKey);

        return $next($request);
    }

    private function failureLimit(Request $request): Limit
    {
        $limiter = RateLimiter::limiter('api-key-auth-failures');

        if ($limiter === null) {
            throw new LogicException('The API key authentication rate limiter is not registered.');
        }

        $limit = $limiter($request);

        if (! $limit instanceof Limit) {
            throw new LogicException('The API key authentication rate limiter is invalid.');
        }

        return $limit;
    }

    private function requestedLivemode(Request $request): ?bool
    {
        $route = $request->route();

        if ($route !== null) {
            foreach ($route->parameters() as $parameter) {
                if ($parameter instanceof Model) {
                    if (! array_key_exists('livemode', $parameter->getAttributes())) {
                        continue;
                    }

                    $livemode = $parameter->getAttribute('livemode');

                    return is_bool($livemode) ? $livemode : null;
                }
            }
        }

        $livemode = $request->input('livemode');

        return match (true) {
            $livemode === true, $livemode === 1, $livemode === '1', $livemode === 'true' => true,
            $livemode === false, $livemode === 0, $livemode === '0', $livemode === 'false' => false,
            default => null,
        };
    }

    private function livemodeFromCredential(?string $secret): ?bool
    {
        if ($secret === null) {
            return null;
        }

        return match (true) {
            str_starts_with($secret, 'sk_live_'), str_starts_with($secret, 'rk_live_') => true,
            str_starts_with($secret, 'sk_test_'), str_starts_with($secret, 'rk_test_') => false,
            default => null,
        };
    }

    private function recordFailure(
        Request $request,
        ?ApiKey $apiKey,
        ?bool $livemode,
        string $reason,
        string $limiterKey,
        Limit $limit,
    ): void {
        Log::warning('api_key.authentication_failed', [
            'key_public_id' => $apiKey?->public_id,
            'merchant_public_id' => $apiKey?->merchant?->public_id,
            'livemode' => $livemode,
            'request_id' => $request->attributes->get('request_id'),
            'route' => $request->route()?->getName() ?? 'unknown_action',
            'action' => $request->route()?->getActionName() ?? 'unknown_action',
            'timestamp_utc' => now('UTC')->format('Y-m-d\\TH:i:s\\Z'),
            'failure_reason' => $reason,
        ]);

        RateLimiter::hit($limiterKey, $limit->decaySeconds);
    }
}
