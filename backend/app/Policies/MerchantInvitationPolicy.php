<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\MerchantInvitation;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class MerchantInvitationPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return null;
    }

    public function resend(User $user, MerchantInvitation $invitation): bool
    {
        return Gate::forUser($user)->allows('inviteMembers', $invitation->merchant);
    }

    public function accept(User $user, MerchantInvitation $invitation): bool
    {
        return $user->disabled_at === null
            && mb_strtolower(trim($user->email)) === $invitation->email;
    }
}
