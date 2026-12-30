<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Enums\MerchantRole;
use App\Exceptions\MerchantOperationConflict;
use App\Exceptions\TenantAccessNotFound;
use App\Models\Merchant;
use App\Models\MerchantInvitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class MerchantInvitationService
{
    public function create(User $actor, Merchant $merchant, string $email, MerchantRole $role): MerchantInvitation
    {
        return DB::transaction(function () use ($actor, $merchant, $email, $role): MerchantInvitation {
            $lockedMerchant = $this->lockMerchant($merchant);
            Gate::forUser($actor)->authorize('inviteMembers', $lockedMerchant);
            $email = mb_strtolower(trim($email));

            if ($this->emailBelongsToMerchant($lockedMerchant, $email)) {
                throw new MerchantOperationConflict(
                    'recipient_already_member',
                    'This email already belongs to a merchant member.',
                    'email',
                );
            }

            if (MerchantInvitation::query()
                ->forMerchant($lockedMerchant)
                ->where('email', $email)
                ->whereNull('accepted_at')
                ->exists()) {
                throw new MerchantOperationConflict(
                    'invitation_already_pending',
                    'A pending invitation already exists for this email.',
                    'email',
                );
            }

            $invitation = MerchantInvitation::query()->create([
                'public_id' => 'inv_'.Str::random(32),
                'merchant_id' => $lockedMerchant->getKey(),
                'email' => $email,
                'role' => $role,
                'token_hash' => null,
                'invited_by' => $actor->getKey(),
                'expires_at' => now()->addDays(7),
                'accepted_at' => null,
            ]);

            $this->stageDelivery($invitation, $actor);

            return $invitation;
        });
    }

    public function resend(
        User $actor,
        Merchant $merchant,
        MerchantInvitation $invitation,
    ): MerchantInvitation {
        return DB::transaction(function () use ($actor, $merchant, $invitation): MerchantInvitation {
            $lockedMerchant = $this->lockMerchant($merchant);
            $lockedInvitation = MerchantInvitation::query()
                ->forMerchant($lockedMerchant)
                ->whereKey($invitation->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedInvitation === null) {
                throw new TenantAccessNotFound($merchant->public_id, 'resend_invitation');
            }

            Gate::forUser($actor)->authorize('resend', $lockedInvitation);

            if ($lockedInvitation->accepted_at !== null) {
                throw new MerchantOperationConflict(
                    'invitation_already_accepted',
                    'An accepted invitation cannot be resent.',
                );
            }

            if ($this->emailBelongsToMerchant($lockedMerchant, $lockedInvitation->email)) {
                throw new MerchantOperationConflict(
                    'recipient_already_member',
                    'This email already belongs to a merchant member.',
                    'email',
                );
            }

            $pendingDelivery = DB::table('email_outbox')
                ->where('job_type', 'dashboard.invitation_email')
                ->where('payload->invitation_id', $lockedInvitation->getKey())
                ->whereNull('sent_at')
                ->whereNull('failed_at')
                ->exists();

            if ($pendingDelivery) {
                throw new MerchantOperationConflict(
                    'invitation_delivery_pending',
                    'The invitation email is already pending delivery.',
                );
            }

            $lockedInvitation->forceFill([
                'token_hash' => null,
                'expires_at' => now()->addDays(7),
            ])->save();
            $this->stageDelivery($lockedInvitation, $actor);

            return $lockedInvitation;
        });
    }

    public function accept(
        User $actor,
        Merchant $merchant,
        MerchantInvitation $invitation,
        string $token,
    ): MerchantInvitation {
        return DB::transaction(function () use ($actor, $merchant, $invitation, $token): MerchantInvitation {
            $lockedMerchant = $this->lockMerchant($merchant);
            $lockedInvitation = MerchantInvitation::query()
                ->forMerchant($lockedMerchant)
                ->whereKey($invitation->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedInvitation === null) {
                throw new TenantAccessNotFound($merchant->public_id, 'accept_invitation');
            }

            Gate::forUser($actor)->authorize('accept', $lockedInvitation);

            if (! is_string($lockedInvitation->token_hash)
                || ! hash_equals($lockedInvitation->token_hash, hash('sha256', $token))) {
                throw new TenantAccessNotFound($merchant->public_id, 'accept_invitation');
            }

            if ($lockedInvitation->accepted_at !== null) {
                throw new MerchantOperationConflict(
                    'invitation_already_accepted',
                    'This invitation has already been accepted.',
                );
            }

            if ($lockedInvitation->expires_at->lessThanOrEqualTo(now())) {
                throw new MerchantOperationConflict(
                    'invitation_expired',
                    'This invitation has expired.',
                );
            }

            if ($this->emailBelongsToMerchant($lockedMerchant, $lockedInvitation->email)) {
                throw new MerchantOperationConflict(
                    'recipient_already_member',
                    'This email already belongs to a merchant member.',
                    'email',
                );
            }

            DB::table('merchant_user')->insert([
                'merchant_id' => $lockedMerchant->getKey(),
                'user_id' => $actor->getKey(),
                'role' => $lockedInvitation->role->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $lockedInvitation->forceFill(['accepted_at' => now()])->save();

            return $lockedInvitation;
        });
    }

    private function lockMerchant(Merchant $merchant): Merchant
    {
        return Merchant::query()
            ->whereKey($merchant->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function emailBelongsToMerchant(Merchant $merchant, string $email): bool
    {
        return DB::table('merchant_user')
            ->join('users', 'users.id', '=', 'merchant_user.user_id')
            ->where('merchant_user.merchant_id', $merchant->getKey())
            ->whereRaw('LOWER(users.email) = ?', [mb_strtolower(trim($email))])
            ->exists();
    }

    private function stageDelivery(MerchantInvitation $invitation, User $actor): void
    {
        DB::table('email_outbox')->insert([
            'idempotency_key' => 'dashboard-invitation:'.$invitation->getKey().':'.Str::uuid(),
            'job_type' => 'dashboard.invitation_email',
            'user_id' => $actor->getKey(),
            'payload' => json_encode(
                ['invitation_id' => $invitation->getKey()],
                JSON_THROW_ON_ERROR,
            ),
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
