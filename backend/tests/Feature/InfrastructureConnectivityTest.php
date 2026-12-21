<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

it('connects to PostgreSQL', function (): void {
    expect((int) DB::scalar('select 1'))->toBe(1);
});

it('uses the PostgreSQL configuration declared for Compose', function (): void {
    expect(config('database.default'))->toBe('pgsql')
        ->and(config('database.connections.pgsql.database'))->toBe('paymesh')
        ->and(config('database.connections.pgsql.username'))->toBe('paymesh')
        ->and(config('database.connections.pgsql.port'))->toBe('5432');
});

it('reads back values stored in Redis', function (): void {
    $cache = Cache::store('redis');
    $key = 'stack-smoke:'.Str::uuid();

    $cache->put($key, 'redis-ready');

    try {
        expect($cache->get($key))->toBe('redis-ready');
    } finally {
        $cache->forget($key);
    }
});

it('serves the Laravel health endpoint', function (): void {
    /** @var TestCase $this */
    $this->get('/up')->assertOk();
});
