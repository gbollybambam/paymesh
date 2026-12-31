<?php

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\MerchantListRequest;
use App\Http\Resources\Dashboard\MerchantResource;
use App\Models\Merchant;
use App\Models\User;
use App\Services\Dashboard\MerchantTenantResolver;
use App\Services\Dashboard\PublicIdCursorPaginator;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class MerchantController extends Controller
{
    public function index(
        MerchantListRequest $request,
        PublicIdCursorPaginator $paginator,
    ): JsonResponse {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        $query = Merchant::query()
            ->select(['merchants.*', 'merchant_user.role as membership_role'])
            ->join('merchant_user', 'merchant_user.merchant_id', '=', 'merchants.id')
            ->where('merchant_user.user_id', $user->getKey());

        return $paginator->response(
            $query,
            $request,
            $request->limit(),
            $request->startingAfter(),
            $request->endingBefore(),
            static fn (Merchant $merchant): array => MerchantResource::make($merchant)->resolve($request),
        );
    }

    public function show(
        MerchantListRequest $request,
        string $merchant,
        MerchantTenantResolver $tenantResolver,
    ): MerchantResource {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        $activeMerchant = $tenantResolver->resolveActive($user, $merchant);
        Gate::forUser($user)->authorize('view', $activeMerchant);
        $activeMerchant->setAttribute(
            'membership_role',
            $user->merchants()->whereKey($activeMerchant->getKey())->value('merchant_user.role'),
        );

        return MerchantResource::make($activeMerchant);
    }
}
