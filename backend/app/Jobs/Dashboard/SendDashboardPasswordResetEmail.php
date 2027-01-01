<?php

declare(strict_types=1);

namespace App\Jobs\Dashboard;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

class SendDashboardPasswordResetEmail implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public int $uniqueFor = 300;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60, 120, 300];

    public function __construct(
        public readonly int $userId,
        public readonly string $idempotencyKey,
    ) {}

    public function uniqueId(): string
    {
        return $this->idempotencyKey;
    }

    public function handle(): void
    {
        if (config('mail.default') === 'log' && ! app()->environment('testing')) {
            throw new LogicException('Password reset email delivery requires a non-logging mailer.');
        }

        /** @var array{user: User, token: string, outbox_id: int}|null $delivery */
        $delivery = DB::transaction(function (): ?array {
            $outboxRow = DB::table('email_outbox')
                ->where('idempotency_key', $this->idempotencyKey)
                ->where('job_type', 'dashboard.password_reset_email')
                ->lockForUpdate()
                ->first();

            if ($outboxRow === null
                || (int) $outboxRow->user_id !== $this->userId
                || $outboxRow->sent_at !== null
                || $outboxRow->failed_at !== null) {
                return null;
            }

            $payload = json_decode((string) $outboxRow->payload, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($payload)
                || ! isset($payload['encrypted_token'])
                || ! is_string($payload['encrypted_token'])
                || $payload['encrypted_token'] === '') {
                throw new LogicException('The staged password reset email payload is invalid.');
            }

            $user = User::query()->whereKey($this->userId)->lockForUpdate()->first();

            if ($user === null || $user->disabled_at !== null) {
                unset($payload['encrypted_token']);
                DB::table('email_outbox')
                    ->where('id', $outboxRow->id)
                    ->update([
                        'failed_at' => now(),
                        'last_error' => 'Account is no longer eligible for password reset delivery.',
                        'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                        'updated_at' => now(),
                    ]);

                return null;
            }

            return [
                'user' => $user,
                'token' => Crypt::decryptString($payload['encrypted_token']),
                'outbox_id' => (int) $outboxRow->id,
            ];
        });

        if ($delivery === null) {
            return;
        }

        $delivery['user']->sendPasswordResetNotification($delivery['token']);

        DB::transaction(function () use ($delivery): void {
            $outboxRow = DB::table('email_outbox')
                ->where('id', $delivery['outbox_id'])
                ->whereNull('sent_at')
                ->lockForUpdate()
                ->first();

            if ($outboxRow === null) {
                return;
            }

            $payload = json_decode((string) $outboxRow->payload, true, 512, JSON_THROW_ON_ERROR);

            if (is_array($payload)) {
                unset($payload['encrypted_token']);
            } else {
                $payload = [];
            }

            DB::table('email_outbox')
                ->where('id', $outboxRow->id)
                ->update([
                    'sent_at' => now(),
                    'locked_until' => null,
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'last_error' => null,
                    'updated_at' => now(),
                ]);
        });
    }

    public function failed(Throwable $exception): void
    {
        DB::transaction(function () use ($exception): void {
            $outboxRow = DB::table('email_outbox')
                ->where('idempotency_key', $this->idempotencyKey)
                ->whereNull('sent_at')
                ->whereNull('failed_at')
                ->lockForUpdate()
                ->first();

            if ($outboxRow === null) {
                return;
            }

            $payload = json_decode((string) $outboxRow->payload, true, 512, JSON_THROW_ON_ERROR);

            if (is_array($payload)) {
                unset($payload['encrypted_token']);
            } else {
                $payload = [];
            }

            DB::table('email_outbox')
                ->where('id', $outboxRow->id)
                ->update([
                    'failed_at' => now(),
                    'locked_until' => null,
                    'last_error' => mb_substr($exception->getMessage(), 0, 1000),
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
        });
    }
}
