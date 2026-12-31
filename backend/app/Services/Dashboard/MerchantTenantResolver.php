<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Exceptions\TenantAccessNotFound;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Support\Facades\Route;

class MerchantTenantResolver
{
    public function resolveActive(User $user, string $merchantPublicId): Merchant
    {
        $merchant = Merchant::query()->where('public_id', $merchantPublicId)->first();

        if ($merchant === null || ! $merchant->users()->whereKey($user->getKey())->exists()) {
            throw new TenantAccessNotFound($merchantPublicId, $this->currentAction());
        }

        return $merchant;
    }

    public function resolveByPublicId(string $merchantPublicId): Merchant
    {
        $merchant = Merchant::query()->where('public_id', $merchantPublicId)->first();

        if ($merchant === null) {
            throw new TenantAccessNotFound($merchantPublicId, $this->currentAction());
        }

        return $merchant;
    }

    private function currentAction(): string
    {
        $action = Route::currentRouteName();

        return is_string($action) ? $action : 'merchant_access';
    }
}
