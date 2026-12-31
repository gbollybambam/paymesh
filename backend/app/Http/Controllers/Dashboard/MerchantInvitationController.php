<?php

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Exceptions\TenantAccessNotFound;
use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\AcceptMerchantInvitationRequest;
use App\Http\Requests\Dashboard\CreateMerchantInvitationRequest;
use App\Http\Resources\Dashboard\MerchantInvitationResource;
use App\Models\Merchant;
use App\Models\MerchantInvitation;
use App\Models\User;
use App\Services\Dashboard\MerchantInvitationService;
use App\Services\Dashboard\MerchantTenantResolver;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class MerchantInvitationController extends Controller
{
    public function store(
        CreateMerchantInvitationRequest $request,
        string $merchant,
        MerchantTenantResolver $tenantResolver,
        MerchantInvitationService $invitations,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        $activeMerchant = $tenantResolver->resolveActive($actor, $merchant);
        Gate::forUser($actor)->authorize('inviteMembers', $activeMerchant);
        $invitation = $invitations->create(
            $actor,
            $activeMerchant,
            $request->normalizedEmail(),
            $request->role(),
        );

        return MerchantInvitationResource::make($invitation)
            ->response()
            ->setStatusCode(201);
    }

    public function resend(
        Request $request,
        string $merchant,
        string $invitation,
        MerchantTenantResolver $tenantResolver,
        MerchantInvitationService $invitations,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        $activeMerchant = $tenantResolver->resolveActive($actor, $merchant);
        $model = $this->resolveInvitation($activeMerchant, $invitation);
        Gate::forUser($actor)->authorize('resend', $model);
        $resent = $invitations->resend($actor, $activeMerchant, $model);

        return MerchantInvitationResource::make($resent)
            ->response()
            ->setStatusCode(202);
    }

    public function accept(
        AcceptMerchantInvitationRequest $request,
        string $merchant,
        string $invitation,
        MerchantTenantResolver $tenantResolver,
        MerchantInvitationService $invitations,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        $activeMerchant = $tenantResolver->resolveByPublicId($merchant);
        $model = $this->resolveInvitation($activeMerchant, $invitation);
        Gate::forUser($actor)->authorize('accept', $model);
        $accepted = $invitations->accept($actor, $activeMerchant, $model, $request->token());

        return response()->json([
            'id' => $accepted->public_id,
            'object' => 'merchant_membership',
            'created' => now()->timestamp,
            'livemode' => false,
            'merchant_id' => $activeMerchant->public_id,
            'user_id' => $actor->public_id,
            'role' => $accepted->role->value,
        ]);
    }

    private function resolveInvitation(Merchant $merchant, string $invitationPublicId): MerchantInvitation
    {
        $invitation = MerchantInvitation::query()
            ->forMerchant($merchant)
            ->where('public_id', $invitationPublicId)
            ->first();

        if ($invitation === null) {
            throw new TenantAccessNotFound($merchant->public_id, 'invitation_access');
        }

        return $invitation;
    }
}
