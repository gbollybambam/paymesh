<?php

declare(strict_types=1);

use App\Enums\MerchantRole;
use App\Models\Merchant;
use App\Models\MerchantInvitation;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(RefreshDatabase::class);

function merchantConcurrencyChild(
    string $action,
    User $actor,
    Merchant $merchant,
    string $target,
    string $ready,
    string $release,
    ?string $stdin = null,
): Process {
    $process = new Process([
        PHP_BINARY,
        __DIR__.'/../Support/run_merchant_concurrent_action.php',
        $action,
        (string) $actor->getKey(),
        $merchant->public_id,
        $target,
        $ready,
        $release,
    ]);

    if ($stdin !== null) {
        $process->setInput($stdin);
    }

    $process->setTimeout(60);

    return $process;
}

/**
 * @param  list<Process>  $processes
 * @param  list<string>  $readyPaths
 * @return list<array{result: string, code?: string}>
 */
function runConcurrentMerchantActions(array $processes, array $readyPaths, string $releasePath, Connection $lockHolder): array
{
    foreach ($processes as $process) {
        $process->start();
    }

    while (count(array_filter($readyPaths, 'file_exists')) !== count($readyPaths)) {
        foreach ($processes as $process) {
            if (! $process->isRunning()) {
                throw new RuntimeException($process->getErrorOutput().$process->getOutput());
            }
        }

        usleep(1000);
    }

    touch($releasePath);

    while (true) {
        $lockHolder->selectOne('select pg_stat_clear_snapshot()');
        $lockWaiters = (int) $lockHolder->selectOne(
            "select count(*) as count from pg_stat_activity
             where datname = current_database()
               and state = 'active'
               and wait_event_type = 'Lock'
               and pid <> pg_backend_pid()",
        )->count;

        if ($lockWaiters >= count($processes)) {
            break;
        }

        if (count(array_filter($processes, static fn (Process $process): bool => $process->isRunning())) !== count($processes)) {
            break;
        }

        usleep(1000);
    }

    $lockHolder->commit();
    $results = [];

    foreach ($processes as $process) {
        $process->wait();
        if (! $process->isSuccessful()) {
            throw new RuntimeException($process->getErrorOutput().$process->getOutput());
        }

        $decoded = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded) || ! isset($decoded['result']) || ! is_string($decoded['result'])) {
            throw new RuntimeException('The concurrent worker returned an invalid result.');
        }

        $results[] = $decoded;
    }

    return $results;
}

function startMerchantRaceLock(int $merchantId): Connection
{
    $connectionConfig = config('database.connections.'.config('database.default'));
    config(['database.connections.merchant_race_lock' => $connectionConfig]);
    DB::purge('merchant_race_lock');
    $connection = DB::connection('merchant_race_lock');
    $connection->beginTransaction();
    $connection->table('merchants')->where('id', $merchantId)->lockForUpdate()->firstOrFail();

    return $connection;
}

function commitTestFixtureTransaction(): void
{
    $connection = DB::connection();
    if ($connection->transactionLevel() > 0) {
        $connection->commit();
    }
}

it('serializes concurrent ownership transfers without creating multiple owners', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $firstTarget = User::factory()->create();
    $secondTarget = User::factory()->create();
    $merchant = Merchant::factory()->create();
    $merchant->users()->attach($owner->getKey(), ['role' => MerchantRole::Owner->value]);
    $merchant->users()->attach($firstTarget->getKey(), ['role' => MerchantRole::Viewer->value]);
    $merchant->users()->attach($secondTarget->getKey(), ['role' => MerchantRole::Viewer->value]);
    commitTestFixtureTransaction();

    $lockHolder = startMerchantRaceLock((int) $merchant->getKey());
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'paymesh-transfer-race-'.Str::random(16);
    mkdir($directory);
    $release = $directory.DIRECTORY_SEPARATOR.'release';
    $firstReady = $directory.DIRECTORY_SEPARATOR.'first-ready';
    $secondReady = $directory.DIRECTORY_SEPARATOR.'second-ready';

    try {
        $results = runConcurrentMerchantActions([
            merchantConcurrencyChild('transfer', $owner, $merchant, (string) $firstTarget->getKey(), $firstReady, $release),
            merchantConcurrencyChild('transfer', $owner, $merchant, (string) $secondTarget->getKey(), $secondReady, $release),
        ], [$firstReady, $secondReady], $release, $lockHolder);
    } finally {
        if ($lockHolder->transactionLevel() > 0) {
            $lockHolder->rollBack();
        }

        DB::purge('merchant_race_lock');
        @unlink($firstReady);
        @unlink($secondReady);
        @unlink($release);
        @rmdir($directory);
    }

    expect(collect($results)->pluck('result')->sort()->values()->all())->toBe(['accepted', 'conflict'])
        ->and(collect($results)->pluck('code')->filter()->values()->all())->toBe(['ownership_transfer_conflict'])
        ->and(DB::table('merchant_user')
            ->where('merchant_id', $merchant->getKey())
            ->where('role', MerchantRole::Owner->value)
            ->count())->toBe(1);

    DB::table('merchant_user')->where('merchant_id', $merchant->getKey())->delete();
    DB::table('merchants')->where('id', $merchant->getKey())->delete();
    DB::table('users')->whereIn('id', [$owner->getKey(), $firstTarget->getKey(), $secondTarget->getKey()])->delete();
});

it('serializes concurrent owner leaves so one owner remains', function (): void {
    /** @var TestCase $this */
    $firstOwner = User::factory()->create();
    $secondOwner = User::factory()->create();
    $merchant = Merchant::factory()->create();
    $merchant->users()->attach($firstOwner->getKey(), ['role' => MerchantRole::Owner->value]);
    $merchant->users()->attach($secondOwner->getKey(), ['role' => MerchantRole::Owner->value]);
    commitTestFixtureTransaction();

    $lockHolder = startMerchantRaceLock((int) $merchant->getKey());
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'paymesh-leave-race-'.Str::random(16);
    mkdir($directory);
    $release = $directory.DIRECTORY_SEPARATOR.'release';
    $firstReady = $directory.DIRECTORY_SEPARATOR.'first-ready';
    $secondReady = $directory.DIRECTORY_SEPARATOR.'second-ready';

    try {
        $results = runConcurrentMerchantActions([
            merchantConcurrencyChild('leave', $firstOwner, $merchant, '-', $firstReady, $release),
            merchantConcurrencyChild('leave', $secondOwner, $merchant, '-', $secondReady, $release),
        ], [$firstReady, $secondReady], $release, $lockHolder);
    } finally {
        if ($lockHolder->transactionLevel() > 0) {
            $lockHolder->rollBack();
        }

        DB::purge('merchant_race_lock');
        @unlink($firstReady);
        @unlink($secondReady);
        @unlink($release);
        @rmdir($directory);
    }

    expect(collect($results)->pluck('result')->sort()->values()->all())->toBe(['accepted', 'conflict'])
        ->and(collect($results)->pluck('code')->filter()->values()->all())->toBe(['last_owner_required'])
        ->and(DB::table('merchant_user')
            ->where('merchant_id', $merchant->getKey())
            ->where('role', MerchantRole::Owner->value)
            ->count())->toBe(1);

    DB::table('merchant_user')->where('merchant_id', $merchant->getKey())->delete();
    DB::table('merchants')->where('id', $merchant->getKey())->delete();
    DB::table('users')->whereIn('id', [$firstOwner->getKey(), $secondOwner->getKey()])->delete();
});

it('serializes concurrent owner removals so one owner remains', function (): void {
    /** @var TestCase $this */
    $firstOwner = User::factory()->create();
    $secondOwner = User::factory()->create();
    $merchant = Merchant::factory()->create();
    $merchant->users()->attach($firstOwner->getKey(), ['role' => MerchantRole::Owner->value]);
    $merchant->users()->attach($secondOwner->getKey(), ['role' => MerchantRole::Owner->value]);
    commitTestFixtureTransaction();

    $lockHolder = startMerchantRaceLock((int) $merchant->getKey());
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'paymesh-remove-race-'.Str::random(16);
    mkdir($directory);
    $release = $directory.DIRECTORY_SEPARATOR.'release';
    $firstReady = $directory.DIRECTORY_SEPARATOR.'first-ready';
    $secondReady = $directory.DIRECTORY_SEPARATOR.'second-ready';

    try {
        $results = runConcurrentMerchantActions([
            merchantConcurrencyChild('remove', $firstOwner, $merchant, (string) $secondOwner->getKey(), $firstReady, $release),
            merchantConcurrencyChild('remove', $secondOwner, $merchant, (string) $firstOwner->getKey(), $secondReady, $release),
        ], [$firstReady, $secondReady], $release, $lockHolder);
    } finally {
        if ($lockHolder->transactionLevel() > 0) {
            $lockHolder->rollBack();
        }

        DB::purge('merchant_race_lock');
        @unlink($firstReady);
        @unlink($secondReady);
        @unlink($release);
        @rmdir($directory);
    }

    expect(collect($results)->pluck('result')->sort()->values()->all())->toBe(['accepted', 'conflict'])
        ->and(collect($results)->pluck('code')->filter()->values()->all())->toBe(['permission_denied'])
        ->and(DB::table('merchant_user')
            ->where('merchant_id', $merchant->getKey())
            ->where('role', MerchantRole::Owner->value)
            ->count())->toBe(1);

    DB::table('merchant_user')->where('merchant_id', $merchant->getKey())->delete();
    DB::table('merchants')->where('id', $merchant->getKey())->delete();
    DB::table('users')->whereIn('id', [$firstOwner->getKey(), $secondOwner->getKey()])->delete();
});

it('consumes an invitation once under concurrent acceptance', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'concurrent-accept@example.test']);
    $merchant = Merchant::factory()->create();
    $merchant->users()->attach($owner->getKey(), ['role' => MerchantRole::Owner->value]);
    $invitation = MerchantInvitation::query()->create([
        'public_id' => 'inv_'.Str::random(32),
        'merchant_id' => $merchant->getKey(),
        'email' => $invitee->email,
        'role' => MerchantRole::Viewer->value,
        'token_hash' => hash('sha256', 'concurrent-invitation-token'),
        'invited_by' => $owner->getKey(),
        'expires_at' => now()->addDays(7),
        'accepted_at' => null,
    ]);
    commitTestFixtureTransaction();

    $lockHolder = DB::connection();
    $lockHolder->beginTransaction();
    $lockHolder->table('merchant_invitations')->where('id', $invitation->getKey())->lockForUpdate()->firstOrFail();
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'paymesh-invite-race-'.Str::random(16);
    mkdir($directory);
    $release = $directory.DIRECTORY_SEPARATOR.'release';
    $firstReady = $directory.DIRECTORY_SEPARATOR.'first-ready';
    $secondReady = $directory.DIRECTORY_SEPARATOR.'second-ready';

    try {
        $results = runConcurrentMerchantActions([
            merchantConcurrencyChild(
                'accept',
                $invitee,
                $merchant,
                $invitation->public_id,
                $firstReady,
                $release,
                'concurrent-invitation-token',
            ),
            merchantConcurrencyChild(
                'accept',
                $invitee,
                $merchant,
                $invitation->public_id,
                $secondReady,
                $release,
                'concurrent-invitation-token',
            ),
        ], [$firstReady, $secondReady], $release, $lockHolder);
    } finally {
        if ($lockHolder->transactionLevel() > 0) {
            $lockHolder->rollBack();
        }

        @unlink($firstReady);
        @unlink($secondReady);
        @unlink($release);
        @rmdir($directory);
    }

    expect(collect($results)->pluck('result')->sort()->values()->all())->toBe(['accepted', 'conflict'])
        ->and(collect($results)->pluck('code')->filter()->values()->all())->toBe(['invitation_already_accepted'])
        ->and(DB::table('merchant_user')
            ->where('merchant_id', $merchant->getKey())
            ->where('user_id', $invitee->getKey())
            ->count())->toBe(1);

    DB::table('merchant_user')->where('merchant_id', $merchant->getKey())->delete();
    DB::table('merchant_invitations')->where('id', $invitation->getKey())->delete();
    DB::table('merchants')->where('id', $merchant->getKey())->delete();
    DB::table('users')->whereIn('id', [$owner->getKey(), $invitee->getKey()])->delete();
});
