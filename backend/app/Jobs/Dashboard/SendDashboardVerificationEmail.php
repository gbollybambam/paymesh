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
        $outboxRow = DB::table('email_outbox')
            ->where('idempotency_key', $this->idempotencyKey)
            ->first();

        if ($outboxRow === null || $outboxRow->sent_at !== null) {
            return;
        }

        $user = User::query()->find($this->userId);

        if ($user === null || $user->disabled_at !== null || $user->email_verified_at !== null) {
            return;
        }

        if ($user->public_id !== $this->payload['user_public_id']) {
            throw new LogicException('The staged verification email payload does not match its user.');
        }

        $user->notify(new DashboardVerifyEmail);

        DB::table('email_outbox')
            ->where('idempotency_key', $this->idempotencyKey)
            ->whereNull('sent_at')
            ->update([
                'sent_at' => now(),
                'updated_at' => now(),
            ]);
    }
}
