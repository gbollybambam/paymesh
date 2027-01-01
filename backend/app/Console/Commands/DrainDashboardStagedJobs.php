<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\Dashboard\SendDashboardInvitationEmail;
use App\Jobs\Dashboard\SendDashboardPasswordResetEmail;
use App\Jobs\Dashboard\SendDashboardVerificationEmail;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

class DrainDashboardStagedJobs extends Command
{
    private const BATCH_SIZE = 25;

    private const LEASE_MINUTES = 5;

    private const MAX_ATTEMPTS = 5;

    private const SUPPORTED_JOB_TYPES = [
        'dashboard.verify_email',
        'dashboard.invitation_email',
        'dashboard.password_reset_email',
    ];

    protected $signature = 'dashboard:drain-staged-jobs';

    protected $description = 'Dispatch staged dashboard email jobs to the Redis queue.';

    public function handle(): int
    {
        $claimedRows = $this->claimBatch();
        $hasFailures = false;

        foreach ($claimedRows as $row) {
            try {
                $payload = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);

                if (! is_array($payload) || $row['user_id'] <= 0) {
                    throw new \UnexpectedValueException('The staged email payload or account id is invalid.');
                }

                if ($row['job_type'] === 'dashboard.verify_email') {
                    if (! isset($payload['user_public_id'])
                        || ! is_string($payload['user_public_id'])
                        || $payload['user_public_id'] === '') {
                        throw new \UnexpectedValueException('The staged verification email payload is invalid.');
                    }

                    $job = new SendDashboardVerificationEmail(
                        $row['user_id'],
                        $row['idempotency_key'],
                        ['user_public_id' => $payload['user_public_id']],
                    );
                } elseif ($row['job_type'] === 'dashboard.invitation_email') {
                    if (! isset($payload['invitation_id'])
                        || ! is_int($payload['invitation_id'])
                        || $payload['invitation_id'] <= 0) {
                        throw new \UnexpectedValueException('The staged invitation email payload is invalid.');
                    }

                    $job = new SendDashboardInvitationEmail(
                        $payload['invitation_id'],
                        $row['idempotency_key'],
                    );
                } elseif ($row['job_type'] === 'dashboard.password_reset_email') {
                    if (! isset($payload['encrypted_token'])
                        || ! is_string($payload['encrypted_token'])
                        || $payload['encrypted_token'] === '') {
                        throw new \UnexpectedValueException('The staged password reset email payload is invalid.');
                    }

                    $job = new SendDashboardPasswordResetEmail(
                        $row['user_id'],
                        $row['idempotency_key'],
                    );
                } else {
                    throw new \UnexpectedValueException('The staged email job type is invalid.');
                }

                $job->onConnection('redis');
            } catch (Throwable $exception) {
                $this->recordProcessingFailure($row['id'], $exception);
                $this->error("Could not process staged email job {$row['id']}; failure recorded.");
                $hasFailures = true;

                continue;
            }

            try {
                dispatch($job);
            } catch (Throwable $exception) {
                $this->recordPushFailure($row['id'], $exception);
                $this->error("Could not dispatch staged email job {$row['id']}; failure recorded.");
                $hasFailures = true;

                continue;
            }

            DB::transaction(function () use ($row): void {
                DB::table('email_outbox')
                    ->where('id', $row['id'])
                    ->whereNull('dispatched_at')
                    ->update([
                        'locked_until' => null,
                        'dispatched_at' => now(),
                        'last_error' => null,
                        'updated_at' => now(),
                    ]);
            });
        }

        return $hasFailures ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<array{id: int, idempotency_key: string, user_id: int, job_type: string, payload: string}>
     */
    private function claimBatch(): array
    {
        return DB::transaction(function (): array {
            $now = now();
            $leaseUntil = $now->copy()->addMinutes(self::LEASE_MINUTES);

            $rows = DB::table('email_outbox')
                ->whereIn('job_type', self::SUPPORTED_JOB_TYPES)
                ->whereNull('dispatched_at')
                ->whereNull('sent_at')
                ->whereNull('failed_at')
                ->where('attempts', '<', self::MAX_ATTEMPTS)
                ->where(static function (Builder $query) use ($now): void {
                    $query->whereNull('locked_until')
                        ->orWhere('locked_until', '<=', $now);
                })
                ->orderBy('id')
                ->lock('for update skip locked')
                ->limit(self::BATCH_SIZE)
                ->get(['id', 'idempotency_key', 'user_id', 'job_type', 'payload']);

            $claimedRows = [];

            foreach ($rows as $row) {
                DB::table('email_outbox')
                    ->where('id', $row->id)
                    ->update([
                        'locked_until' => $leaseUntil,
                        'updated_at' => $now,
                    ]);

                $claimedRows[] = [
                    'id' => (int) $row->id,
                    'idempotency_key' => (string) $row->idempotency_key,
                    'user_id' => (int) $row->user_id,
                    'job_type' => (string) $row->job_type,
                    'payload' => (string) $row->payload,
                ];
            }

            return $claimedRows;
        });
    }

    private function recordPushFailure(int $id, Throwable $exception): void
    {
        DB::transaction(function () use ($id, $exception): void {
            $row = DB::table('email_outbox')
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            if ($row === null || $row->dispatched_at !== null) {
                return;
            }

            $attempts = min((int) $row->attempts + 1, self::MAX_ATTEMPTS);

            DB::table('email_outbox')
                ->where('id', $id)
                ->update([
                    'attempts' => $attempts,
                    'locked_until' => null,
                    'last_error' => mb_substr($exception->getMessage(), 0, 1000),
                    'failed_at' => $attempts >= self::MAX_ATTEMPTS ? now() : null,
                    'updated_at' => now(),
                ]);
        });
    }

    private function recordProcessingFailure(int $id, Throwable $exception): void
    {
        DB::transaction(function () use ($id, $exception): void {
            $row = DB::table('email_outbox')
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            if ($row === null || $row->dispatched_at !== null || $row->sent_at !== null || $row->failed_at !== null) {
                return;
            }

            DB::table('email_outbox')
                ->where('id', $id)
                ->update([
                    'locked_until' => null,
                    'last_error' => mb_substr($exception->getMessage(), 0, 1000),
                    'failed_at' => now(),
                    'updated_at' => now(),
                ]);
        });
    }
}
