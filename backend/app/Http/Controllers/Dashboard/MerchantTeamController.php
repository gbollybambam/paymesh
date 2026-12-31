<?php

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Exceptions\TenantAccessNotFound;
use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\ChangeMerchantMemberRoleRequest;
use App\Http\Requests\Dashboard\MerchantListRequest;
use App\Http\Requests\Dashboard\TransferMerchantOwnershipRequest;
use App\Http\Resources\Dashboard\MerchantMemberResource;
use App\Models\Merchant;
use App\Models\User;
use App\Services\Dashboard\MerchantTeamService;
use App\Services\Dashboard\MerchantTenantResolver;
use App\Services\Dashboard\PublicIdCursorPaginator;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class MerchantTeamController extends Controller
{
    public function index(
        MerchantListRequest $request,
        string $merchant,
        MerchantTenantResolver $tenantResolver,
        PublicIdCursorPaginator $paginator,
    ): JsonResponse {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        $activeMerchant = $tenantResolver->resolveActive($user, $merchant);
        Gate::forUser($user)->authorize('viewTeam', $activeMerchant);
        $query = User::query()
            ->select(['users.*', 'merchant_user.role as membership_role'])
            ->join('merchant_user', 'merchant_user.user_id', '=', 'users.id')
            ->where('merchant_user.merchant_id', $activeMerchant->getKey());

        return $paginator->response(
            $query,
            $request,
            $request->limit(),
            $request->startingAfter(),
            $request->endingBefore(),
            static fn (User $member): array => MerchantMemberResource::make($member)->resolve($request),
        );
    }

    public function update(
        ChangeMerchantMemberRoleRequest $request,
        string $merchant,
        string $user,
        MerchantTenantResolver $tenantResolver,
        MerchantTeamService $team,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        $activeMerchant = $tenantResolver->resolveActive($actor, $merchant);
        $target = $this->resolveMember($activeMerchant, $user);
        $role = $request->role();
        Gate::forUser($actor)->authorize('changeMemberRole', [$activeMerchant, $target, $role]);
        $team->changeRole($actor, $activeMerchant, $target, $role);

        return response()->json(status: 204);
    }

    public function destroy(
        Request $request,
        string $merchant,
        string $user,
        MerchantTenantResolver $tenantResolver,
        MerchantTeamService $team,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        $activeMerchant = $tenantResolver->resolveActive($actor, $merchant);
        $target = $this->resolveMember($activeMerchant, $user);
        Gate::forUser($actor)->authorize('removeMember', [$activeMerchant, $target]);
        $team->removeMember($actor, $activeMerchant, $target);

        return response()->json(status: 204);
    }

    public function leave(
        Request $request,
        string $merchant,
        MerchantTenantResolver $tenantResolver,
        MerchantTeamService $team,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        $activeMerchant = $tenantResolver->resolveActive($actor, $merchant);
        Gate::forUser($actor)->authorize('leave', $activeMerchant);
        $team->leave($actor, $activeMerchant);

        return response()->json(status: 204);
    }

    public function transferOwnership(
        TransferMerchantOwnershipRequest $request,
        string $merchant,
        MerchantTenantResolver $tenantResolver,
        MerchantTeamService $team,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        $activeMerchant = $tenantResolver->resolveActive($actor, $merchant);
        $target = $this->resolveMember($activeMerchant, $request->targetPublicId());
        Gate::forUser($actor)->authorize('transferOwnership', [$activeMerchant, $target]);
        $team->transferOwnership($actor, $activeMerchant, $target);

        return response()->json([
            'id' => $target->public_id,
            'object' => 'merchant_ownership_transfer',
            'created' => now()->timestamp,
            'livemode' => false,
            'owner_id' => $target->public_id,
        ]);
    }

    private function resolveMember(Merchant $merchant, string $userPublicId): User
    {
        $target = $merchant->users()
            ->where('users.public_id', $userPublicId)
            ->first();

        if ($target === null) {
            throw new TenantAccessNotFound($merchant->public_id, 'team_member_access');
        }

        return $target;
    }
}
