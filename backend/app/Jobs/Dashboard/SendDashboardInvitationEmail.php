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
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use LogicException;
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
        if (config('mail.default') === 'log' && ! app()->environment('testing')) {
            throw new LogicException('Invitation email delivery requires a non-logging mailer.');
        }

        /** @var array{
         *     token: string,
         *     email: string,
         *     merchant_name: string,
         *     merchant_public_id: string,
         *     invitation_public_id: string,
         *     outbox_id: int,
         *     payload: array{invitation_id: int, encrypted_token: string}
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

            $payload = json_decode((string) $outboxRow->payload, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($payload)
                || ! isset($payload['invitation_id'], $payload['encrypted_token'])
                || ! is_int($payload['invitation_id'])
                || ! is_string($payload['encrypted_token'])
                || $payload['invitation_id'] !== $this->invitationId) {
                throw new LogicException('The staged invitation email payload is invalid.');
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
                        'updated_at' => now(),
                    ]);

                return null;
            }

            $merchant = $invitation->merchant()->firstOrFail();

            return [
                'token' => Crypt::decryptString($payload['encrypted_token']),
                'email' => $invitation->email,
                'merchant_name' => $merchant->name,
                'merchant_public_id' => $merchant->public_id,
                'invitation_public_id' => $invitation->public_id,
                'outbox_id' => (int) $outboxRow->id,
                'payload' => [
                    'invitation_id' => $payload['invitation_id'],
                    'encrypted_token' => $payload['encrypted_token'],
                ],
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
        } catch (Throwable $exception) {
            Log::error('dashboard.invitation_email.failed', [
                'outbox_id' => $delivery['outbox_id'],
                'invitation_id' => $this->invitationId,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        unset($delivery['payload']['encrypted_token']);
        DB::table('email_outbox')
            ->where('id', $delivery['outbox_id'])
            ->whereNull('sent_at')
            ->update([
                'sent_at' => now(),
                'locked_until' => null,
                'payload' => json_encode($delivery['payload'], JSON_THROW_ON_ERROR),
                'last_error' => null,
                'updated_at' => now(),
            ]);
    }

    public function failed(Throwable $exception): void
    {
        DB::transaction(function () use ($exception): void {
            $outboxRow = DB::table('email_outbox')
                ->where('idempotency_key', $this->idempotencyKey)
                ->whereNull('sent_at')
                ->lockForUpdate()
                ->first();

            if ($outboxRow === null) {
                return;
            }

            $payload = json_decode((string) $outboxRow->payload, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($payload)) {
                throw new LogicException('The staged invitation email payload is invalid.');
            }

            unset($payload['encrypted_token']);
            DB::table('email_outbox')
                ->where('id', $outboxRow->id)
                ->update([
                    'failed_at' => now(),
                    'last_error' => mb_substr($exception->getMessage(), 0, 1000),
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
        });
    }
}
