<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\MerchantRole;
use App\Models\Merchant;
use App\Models\User;

class MerchantPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return null;
    }

    public function view(User $user, Merchant $merchant): bool
    {
        return $this->hasAnyRole($user, $merchant, [
            MerchantRole::Owner,
            MerchantRole::Admin,
            MerchantRole::Developer,
            MerchantRole::Viewer,
        ]);
    }

    public function viewPayments(User $user, Merchant $merchant): bool
    {
        return $this->hasAnyRole($user, $merchant, [
            MerchantRole::Owner,
            MerchantRole::Admin,
            MerchantRole::Developer,
            MerchantRole::Viewer,
        ]);
    }

    public function managePayments(User $user, Merchant $merchant): bool
    {
        return $this->hasAnyRole($user, $merchant, [MerchantRole::Owner, MerchantRole::Admin]);
    }

    public function viewLogs(User $user, Merchant $merchant): bool
    {
        return $this->viewPayments($user, $merchant);
    }

    public function manageApiKeys(User $user, Merchant $merchant): bool
    {
        return $this->hasAnyRole($user, $merchant, [
            MerchantRole::Owner,
            MerchantRole::Admin,
            MerchantRole::Developer,
        ]);
    }

    public function manageWebhooks(User $user, Merchant $merchant): bool
    {
        return $this->manageApiKeys($user, $merchant);
    }

    public function manageSettings(User $user, Merchant $merchant): bool
    {
        return $this->hasAnyRole($user, $merchant, [MerchantRole::Owner, MerchantRole::Admin]);
    }

    public function viewTeam(User $user, Merchant $merchant): bool
    {
        return $this->manageTeam($user, $merchant);
    }

    public function inviteMembers(User $user, Merchant $merchant): bool
    {
        return $this->manageTeam($user, $merchant);
    }

    public function changeMemberRoles(User $user, Merchant $merchant): bool
    {
        return $this->manageTeam($user, $merchant);
    }

    public function changeMemberRole(
        User $user,
        Merchant $merchant,
        User $target,
        MerchantRole $role,
    ): bool {
        if ($role === MerchantRole::Owner || $this->roleFor($merchant, $target) === MerchantRole::Owner) {
            return false;
        }

        return $this->changeMemberRoles($user, $merchant);
    }

    public function removeMembers(User $user, Merchant $merchant): bool
    {
        return $this->manageTeam($user, $merchant);
    }

    public function removeMember(User $user, Merchant $merchant, User $target): bool
    {
        if ($this->roleFor($merchant, $target) === MerchantRole::Owner
            && $this->roleFor($merchant, $user) !== MerchantRole::Owner) {
            return false;
        }

        return $this->removeMembers($user, $merchant);
    }

    public function leave(User $user, Merchant $merchant): bool
    {
        return $this->roleFor($merchant, $user) !== null;
    }

    public function transferOwnership(User $user, Merchant $merchant, User $target): bool
    {
        return $this->roleFor($merchant, $user) === MerchantRole::Owner
            && $this->roleFor($merchant, $target) !== null;
    }

    public function retryOwnershipTransfer(User $user, Merchant $merchant, User $target): bool
    {
        return $this->roleFor($merchant, $user) === MerchantRole::Admin
            && $this->roleFor($merchant, $target) === MerchantRole::Owner;
    }

    private function manageTeam(User $user, Merchant $merchant): bool
    {
        return $this->hasAnyRole($user, $merchant, [MerchantRole::Owner, MerchantRole::Admin]);
    }

    /**
     * @param  list<MerchantRole>  $roles
     */
    private function hasAnyRole(User $user, Merchant $merchant, array $roles): bool
    {
        return in_array($this->roleFor($merchant, $user), $roles, true);
    }

    private function roleFor(Merchant $merchant, User $user): ?MerchantRole
    {
        $role = $merchant->users()
            ->whereKey($user->getKey())
            ->value('merchant_user.role');

        return is_string($role) ? MerchantRole::tryFrom($role) : null;
    }
}
