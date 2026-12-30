<?php

declare(strict_types=1);

use App\Models\Merchant;
use App\Models\User;
use App\Services\Dashboard\BackfillMerchantOwners;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(RefreshDatabase::class);

it('backfills legacy ownership idempotently before the old column is removed', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = Merchant::factory()->create();
    Schema::table('merchants', function (Blueprint $table): void {
        $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
    });
    DB::table('merchants')->where('id', $merchant->getKey())->update(['user_id' => $owner->getKey()]);
    $backfill = new BackfillMerchantOwners;

    $backfill->copyOwners();
    $backfill->copyOwners();
    $backfill->assertEveryMerchantHasOwner();

    expect(DB::table('merchant_user')
        ->where('merchant_id', $merchant->getKey())
        ->where('user_id', $owner->getKey())
        ->where('role', 'owner')
        ->count())->toBe(1);
});

it('refuses to complete ownership migration when a merchant has no owner', function (): void {
    /** @var TestCase $this */
    Merchant::factory()->create();

    expect(fn () => (new BackfillMerchantOwners)->assertEveryMerchantHasOwner())
        ->toThrow(RuntimeException::class, 'Cannot migrate merchants without an owner.');
});

it('enforces unique public ids and merchant membership pairs', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = Merchant::factory()->create();
    $merchant->users()->attach($owner->getKey(), ['role' => 'owner']);

    expect(fn () => DB::table('merchant_user')->insert([
        'merchant_id' => $merchant->getKey(),
        'user_id' => $owner->getKey(),
        'role' => 'owner',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(fn () => Merchant::factory()->create(['public_id' => $merchant->public_id]))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('users')->insert([
        'public_id' => $owner->public_id,
        'name' => 'Duplicate public id',
        'email' => 'duplicate-public-id@example.test',
        'password' => 'not-a-real-password-hash',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});
