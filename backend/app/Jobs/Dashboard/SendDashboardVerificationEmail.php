<?php

declare(strict_types=1);

namespace App\Jobs\Dashboard;

use App\Auth\DashboardVerifyEmail;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

class SendDashboardVerificationEmail implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public int $uniqueFor = 300;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60, 120, 300];

    /**
     * @param  array{user_public_id: string}  $payload
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $idempotencyKey,
        public readonly array $payload,
    ) {}

    public function uniqueId(): string
    {
        return $this->idempotencyKey;
    }

    public function handle(): void
    {
        $user = DB::transaction(function (): ?User {
            $outboxRow = DB::table('email_outbox')
                ->where('idempotency_key', $this->idempotencyKey)
                ->where('job_type', 'dashboard.verify_email')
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
                || ! isset($payload['user_public_id'])
                || ! is_string($payload['user_public_id'])
                || $payload !== $this->payload) {
                throw new LogicException('The staged verification email payload is invalid.');
            }

            $user = User::query()->whereKey($this->userId)->lockForUpdate()->first();

            if ($user === null || $user->disabled_at !== null || $user->email_verified_at !== null) {
                DB::table('email_outbox')
                    ->where('id', $outboxRow->id)
                    ->update([
                        'failed_at' => now(),
                        'last_error' => 'Account is no longer eligible for verification delivery.',
                        'updated_at' => now(),
                    ]);

                return null;
            }

            if ($user->public_id !== $payload['user_public_id']) {
                throw new LogicException('The staged verification email payload does not match its user.');
            }

            return $user;
        });

        if ($user === null) {
            return;
        }

        $user->notify(new DashboardVerifyEmail);

        DB::transaction(function (): void {
            DB::table('email_outbox')
                ->where('idempotency_key', $this->idempotencyKey)
                ->whereNull('sent_at')
                ->update([
                    'sent_at' => now(),
                    'updated_at' => now(),
                ]);
        });
    }

    public function failed(Throwable $exception): void
    {
        DB::table('email_outbox')
            ->where('idempotency_key', $this->idempotencyKey)
            ->where('job_type', 'dashboard.verify_email')
            ->whereNull('sent_at')
            ->whereNull('failed_at')
            ->update([
                'failed_at' => now(),
                'locked_until' => null,
                'last_error' => mb_substr($exception->getMessage(), 0, 1000),
                'updated_at' => now(),
            ]);
    }
}
