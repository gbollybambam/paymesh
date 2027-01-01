<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Enums\MerchantRole;
use App\Exceptions\MerchantOperationConflict;
use App\Exceptions\TenantAccessNotFound;
use App\Models\Merchant;
use App\Models\MerchantInvitation;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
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

            $token = Str::random(64);
            $invitation = MerchantInvitation::query()->create([
                'public_id' => 'inv_'.Str::random(32),
                'merchant_id' => $lockedMerchant->getKey(),
                'email' => $email,
                'role' => $role,
                'token_hash' => hash('sha256', $token),
                'invited_by' => $actor->getKey(),
                'expires_at' => now()->addDays(7),
                'accepted_at' => null,
            ]);

            $this->stageDelivery($invitation, $actor, $token);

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

            $lastAttemptAt = DB::table('email_outbox')
                ->where('job_type', 'dashboard.invitation_email')
                ->where('payload->invitation_id', $lockedInvitation->getKey())
                ->orderByDesc('id')
                ->value('created_at');

            if (is_string($lastAttemptAt) && now()->lessThan(Carbon::parse($lastAttemptAt)->addSeconds(60))) {
                throw new MerchantOperationConflict(
                    'invitation_resend_cooldown',
                    'The invitation cannot be resent again yet.',
                );
            }

            $token = Str::random(64);
            $lockedInvitation->forceFill([
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addDays(7),
            ])->save();
            $this->stageDelivery($lockedInvitation, $actor, $token);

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

            if (! is_string($lockedInvitation->token_hash)
                || ! hash_equals($lockedInvitation->token_hash, hash('sha256', $token))) {
                throw new TenantAccessNotFound($merchant->public_id, 'accept_invitation');
            }

            try {
                DB::table('merchant_user')->insert([
                    'merchant_id' => $lockedMerchant->getKey(),
                    'user_id' => $actor->getKey(),
                    'role' => $lockedInvitation->role->value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23505'
                    || ! str_contains($exception->getMessage(), 'merchant_user_merchant_id_user_id_unique')) {
                    throw $exception;
                }

                throw new MerchantOperationConflict(
                    'recipient_already_member',
                    'This email already belongs to a merchant member.',
                    'email',
                );
            }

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

    private function stageDelivery(MerchantInvitation $invitation, User $actor, string $token): void
    {
        $keyPrefix = 'dashboard-invitation:'.$invitation->getKey().':';
        $version = $this->nextOutboxVersion($invitation, $keyPrefix);
        $idempotencyKey = $keyPrefix.'v'.$version.':'.Str::uuid();

        DB::table('email_outbox')->insert([
            'idempotency_key' => $idempotencyKey,
            'job_type' => 'dashboard.invitation_email',
            'user_id' => $actor->getKey(),
            'payload' => json_encode(
                [
                    'invitation_id' => $invitation->getKey(),
                    'encrypted_token' => Crypt::encryptString($token),
                ],
                JSON_THROW_ON_ERROR,
            ),
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function nextOutboxVersion(MerchantInvitation $invitation, string $keyPrefix): int
    {
        $keys = DB::table('email_outbox')
            ->where('job_type', 'dashboard.invitation_email')
            ->where('idempotency_key', 'like', $keyPrefix.'v%')
            ->pluck('idempotency_key');
        $maxVersion = 0;
        $pattern = '/^'.preg_quote($keyPrefix, '/').'v([1-9][0-9]*)(?::|$)/';

        foreach ($keys as $key) {
            if (! is_string($key) || preg_match($pattern, $key, $matches) !== 1) {
                continue;
            }

            $version = filter_var($matches[1], FILTER_VALIDATE_INT);

            if (is_int($version)) {
                $maxVersion = max($maxVersion, $version);
            }
        }

        return $maxVersion + 1;
    }
}
