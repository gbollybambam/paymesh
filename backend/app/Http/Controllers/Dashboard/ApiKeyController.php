<?php

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\ApiKeyListRequest;
use App\Http\Requests\Dashboard\CreateApiKeyRequest;
use App\Http\Requests\Dashboard\RotateApiKeyRequest;
use App\Http\Resources\Dashboard\ApiKeyResource;
use App\Models\User;
use App\Services\ApiKeys\ApiKeyService;
use App\Services\Dashboard\IdempotencyService;
use App\Services\Dashboard\MerchantTenantResolver;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ApiKeyController extends Controller
{
    public function index(
        ApiKeyListRequest $request,
        string $merchant,
        MerchantTenantResolver $tenantResolver,
        ApiKeyService $apiKeys,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        $activeMerchant = $tenantResolver->resolveActive($actor, $merchant);
        Gate::forUser($actor)->authorize('manageApiKeys', $activeMerchant);
        $result = $apiKeys->list(
            $activeMerchant,
            $request->limit(),
            $request->startingAfter(),
            $request->endingBefore(),
        );
        $data = [];

        foreach ($result['keys'] as $apiKey) {
            $data[] = ApiKeyResource::make($apiKey)->resolve($request);
        }

        return response()->json([
            'object' => 'list',
            'data' => $data,
            'has_more' => $result['has_more'],
        ]);
    }

    public function store(
        CreateApiKeyRequest $request,
        string $merchant,
        MerchantTenantResolver $tenantResolver,
        ApiKeyService $apiKeys,
        IdempotencyService $idempotency,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        $activeMerchant = $tenantResolver->resolveActive($actor, $merchant);
        Gate::forUser($actor)->authorize('manageApiKeys', $activeMerchant);
        $payload = $request->payload();

        return $idempotency->execute(
            $activeMerchant,
            $payload['livemode'],
            $request->idempotencyKey(),
            $payload,
            $request->method(),
            $request->path(),
            function () use ($request, $actor, $activeMerchant, $apiKeys, $payload): JsonResponse {
                $created = $apiKeys->create($actor, $activeMerchant, $payload);

                return (new ApiKeyResource($created['api_key'], $created['secret']))
                    ->response($request)
                    ->setStatusCode(201);
            },
        );
    }

    public function destroy(
        string $merchant,
        string $api_key,
        Request $request,
        MerchantTenantResolver $tenantResolver,
        ApiKeyService $apiKeys,
    ): ApiKeyResource {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        $activeMerchant = $tenantResolver->resolveActive($actor, $merchant);
        Gate::forUser($actor)->authorize('manageApiKeys', $activeMerchant);
        $key = $apiKeys->resolve($activeMerchant, $api_key);

        return ApiKeyResource::make($apiKeys->revoke($actor, $activeMerchant, $key));
    }

    public function rotate(
        RotateApiKeyRequest $request,
        string $merchant,
        string $api_key,
        MerchantTenantResolver $tenantResolver,
        ApiKeyService $apiKeys,
        IdempotencyService $idempotency,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        $activeMerchant = $tenantResolver->resolveActive($actor, $merchant);
        Gate::forUser($actor)->authorize('manageApiKeys', $activeMerchant);
        $key = $apiKeys->resolve($activeMerchant, $api_key);
        $payload = ['immediate' => $request->immediate()];

        return $idempotency->execute(
            $activeMerchant,
            $key->livemode,
            $request->idempotencyKey(),
            $payload,
            $request->method(),
            $request->path(),
            function () use ($request, $actor, $activeMerchant, $key, $apiKeys, $payload): JsonResponse {
                $rotated = $apiKeys->rotate($actor, $activeMerchant, $key, $payload['immediate']);

                return (new ApiKeyResource($rotated['api_key'], $rotated['secret']))
                    ->response($request)
                    ->setStatusCode(201);
            },
        );
    }
}
