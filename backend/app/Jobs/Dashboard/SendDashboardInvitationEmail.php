<?php

declare(strict_types=1);

namespace App\Jobs\Dashboard;

use App\Mail\MerchantInvitationMail;
use App\Models\MerchantInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

class SendDashboardInvitationEmail implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public int $uniqueFor = 300;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60, 120, 300];

    public function __construct(
        public readonly int $invitationId,
        public readonly string $idempotencyKey,
    ) {}

    public function uniqueId(): string
    {
        return $this->idempotencyKey;
    }

    public function handle(): void
    {
        $outboxRow = DB::table('email_outbox')
            ->where('idempotency_key', $this->idempotencyKey)
            ->first();

        if ($outboxRow === null || $outboxRow->sent_at !== null || $outboxRow->failed_at !== null) {
            return;
        }

        $payload = json_decode((string) $outboxRow->payload, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($payload)
            || ! isset($payload['invitation_id'])
            || ! is_int($payload['invitation_id'])
            || $payload['invitation_id'] !== $this->invitationId) {
            throw new LogicException('The staged invitation email payload is invalid.');
        }

        if (config('mail.default') === 'log' && ! app()->environment('testing')) {
            throw new LogicException('Invitation email delivery requires a non-logging mailer.');
        }

        /** @var array{
         *     token: string,
         *     email: string,
         *     merchant_name: string,
         *     merchant_public_id: string,
         *     invitation_public_id: string,
         *     outbox_id: int
         * }|null $delivery
         */
        $delivery = DB::transaction(function (): ?array {
            $outboxRow = DB::table('email_outbox')
                ->where('idempotency_key', $this->idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($outboxRow === null || $outboxRow->sent_at !== null || $outboxRow->failed_at !== null) {
                return null;
            }

            if ($outboxRow->locked_until !== null && Carbon::parse($outboxRow->locked_until)->isFuture()) {
                return null;
            }

            $invitation = MerchantInvitation::query()
                ->whereKey($this->invitationId)
                ->lockForUpdate()
                ->first();

            if ($invitation === null
                || $invitation->accepted_at !== null
                || $invitation->expires_at->lessThanOrEqualTo(now())) {
                DB::table('email_outbox')
                    ->where('id', $outboxRow->id)
                    ->update([
                        'failed_at' => now(),
                        'last_error' => 'Invitation is no longer deliverable.',
                        'locked_until' => null,
                        'updated_at' => now(),
                    ]);

                return null;
            }

            $merchant = $invitation->merchant()->firstOrFail();
            $token = Str::random(64);
            $invitation->forceFill(['token_hash' => hash('sha256', $token)])->save();
            DB::table('email_outbox')
                ->where('id', $outboxRow->id)
                ->update([
                    'locked_until' => now()->addMinutes(5),
                    'updated_at' => now(),
                ]);

            return [
                'token' => $token,
                'email' => $invitation->email,
                'merchant_name' => $merchant->name,
                'merchant_public_id' => $merchant->public_id,
                'invitation_public_id' => $invitation->public_id,
                'outbox_id' => (int) $outboxRow->id,
            ];
        });

        if ($delivery === null) {
            return;
        }

        try {
            Mail::to($delivery['email'])->send(new MerchantInvitationMail(
                $delivery['merchant_name'],
                $delivery['merchant_public_id'],
                $delivery['invitation_public_id'],
                $delivery['token'],
            ));
        } catch (Throwable) {
            DB::table('email_outbox')
                ->where('id', $delivery['outbox_id'])
                ->whereNull('sent_at')
                ->update([
                    'locked_until' => null,
                    'updated_at' => now(),
                ]);

            throw new RuntimeException('Invitation email delivery failed.');
        }

        DB::table('email_outbox')
            ->where('id', $delivery['outbox_id'])
            ->whereNull('sent_at')
            ->update([
                'sent_at' => now(),
                'locked_until' => null,
                'last_error' => null,
                'updated_at' => now(),
            ]);
    }

    public function failed(Throwable $exception): void
    {
        DB::table('email_outbox')
            ->where('idempotency_key', $this->idempotencyKey)
            ->whereNull('sent_at')
            ->update([
                'failed_at' => now(),
                'last_error' => 'Invitation email delivery failed.',
                'locked_until' => null,
                'updated_at' => now(),
            ]);
    }
}
