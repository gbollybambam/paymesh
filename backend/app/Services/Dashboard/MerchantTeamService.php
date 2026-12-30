<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Enums\MerchantRole;
use App\Exceptions\MerchantOperationConflict;
use App\Exceptions\TenantAccessNotFound;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class MerchantTeamService
{
    public function changeRole(User $actor, Merchant $merchant, User $target, MerchantRole $role): void
    {
        Gate::forUser($actor)->authorize('changeMemberRole', [$merchant, $target, $role]);

        DB::transaction(function () use ($actor, $merchant, $target, $role): void {
            $lockedMerchant = $this->lockMerchant($merchant);
            Gate::forUser($actor)->authorize('changeMemberRole', [$lockedMerchant, $target, $role]);
            $targetRole = $this->lockMemberRole($lockedMerchant, $target);

            if ($targetRole === null) {
                throw new TenantAccessNotFound($merchant->public_id, 'change_member_role');
            }

            DB::table('merchant_user')
                ->where('merchant_id', $lockedMerchant->getKey())
                ->where('user_id', $target->getKey())
                ->update(['role' => $role->value, 'updated_at' => now()]);
        });
    }

    public function removeMember(User $actor, Merchant $merchant, User $target): void
    {
        Gate::forUser($actor)->authorize('removeMember', [$merchant, $target]);

        DB::transaction(function () use ($actor, $merchant, $target): void {
            $lockedMerchant = $this->lockMerchant($merchant);
            Gate::forUser($actor)->authorize('removeMember', [$lockedMerchant, $target]);
            $targetRole = $this->lockMemberRole($lockedMerchant, $target);

            if ($targetRole === null) {
                throw new TenantAccessNotFound($merchant->public_id, 'remove_member');
            }

            $this->assertNotLastOwner($lockedMerchant, $targetRole);

            DB::table('merchant_user')
                ->where('merchant_id', $lockedMerchant->getKey())
                ->where('user_id', $target->getKey())
                ->delete();
        });
    }

    public function leave(User $actor, Merchant $merchant): void
    {
        Gate::forUser($actor)->authorize('leave', $merchant);

        DB::transaction(function () use ($actor, $merchant): void {
            $lockedMerchant = $this->lockMerchant($merchant);
            Gate::forUser($actor)->authorize('leave', $lockedMerchant);
            $actorRole = $this->lockMemberRole($lockedMerchant, $actor);

            if ($actorRole === null) {
                throw new TenantAccessNotFound($merchant->public_id, 'leave_merchant');
            }

            $this->assertNotLastOwner($lockedMerchant, $actorRole);

            DB::table('merchant_user')
                ->where('merchant_id', $lockedMerchant->getKey())
                ->where('user_id', $actor->getKey())
                ->delete();
        });
    }

    public function transferOwnership(User $actor, Merchant $merchant, User $target): void
    {
        $canTransfer = Gate::forUser($actor)->allows('transferOwnership', [$merchant, $target]);
        $isStaleRetry = Gate::forUser($actor)->allows('retryOwnershipTransfer', [$merchant, $target]);

        if (! $canTransfer && ! $isStaleRetry) {
            Gate::forUser($actor)->authorize('transferOwnership', [$merchant, $target]);
        }

        DB::transaction(function () use ($actor, $merchant, $target, $canTransfer): void {
            $lockedMerchant = $this->lockMerchant($merchant);
            $actorRole = $this->lockMemberRole($lockedMerchant, $actor);
            $targetRole = $this->lockMemberRole($lockedMerchant, $target);

            if ($actorRole !== MerchantRole::Owner) {
                throw new MerchantOperationConflict(
                    'ownership_transfer_conflict',
                    'The merchant ownership changed before this request completed.',
                );
            }

            if (! $canTransfer) {
                throw new MerchantOperationConflict(
                    'ownership_transfer_conflict',
                    'The merchant ownership changed before this request completed.',
                );
            }

            if ($targetRole === null) {
                throw new TenantAccessNotFound($merchant->public_id, 'transfer_ownership');
            }

            if ($target->getKey() === $actor->getKey() || $targetRole === MerchantRole::Owner) {
                throw new MerchantOperationConflict(
                    'ownership_transfer_conflict',
                    'The requested ownership transfer cannot be completed.',
                );
            }

            DB::table('merchant_user')
                ->where('merchant_id', $lockedMerchant->getKey())
                ->where('user_id', $actor->getKey())
                ->update(['role' => MerchantRole::Admin->value, 'updated_at' => now()]);
            DB::table('merchant_user')
                ->where('merchant_id', $lockedMerchant->getKey())
                ->where('user_id', $target->getKey())
                ->update(['role' => MerchantRole::Owner->value, 'updated_at' => now()]);
        });
    }

    private function lockMerchant(Merchant $merchant): Merchant
    {
        return Merchant::query()
            ->whereKey($merchant->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function lockMemberRole(Merchant $merchant, User $user): ?MerchantRole
    {
        $membership = DB::table('merchant_user')
            ->where('merchant_id', $merchant->getKey())
            ->where('user_id', $user->getKey())
            ->lockForUpdate()
            ->first();

        if ($membership === null || ! is_string($membership->role)) {
            return null;
        }

        return MerchantRole::tryFrom($membership->role);
    }

    private function assertNotLastOwner(Merchant $merchant, ?MerchantRole $role): void
    {
        if ($role !== MerchantRole::Owner) {
            return;
        }

        $ownerCount = DB::table('merchant_user')
            ->where('merchant_id', $merchant->getKey())
            ->where('role', MerchantRole::Owner->value)
            ->count();

        if ($ownerCount <= 1) {
            throw new MerchantOperationConflict(
                'last_owner_required',
                'A merchant must have at least one owner.',
            );
        }
    }
}
