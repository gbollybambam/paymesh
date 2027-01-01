<?php

declare(strict_types=1);

use App\Enums\MerchantRole;
use App\Models\ApiKey;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'api_keys.current_pepper_version' => 'v1',
        'api_keys.peppers' => ['v1' => 'test-api-key-pepper'],
        'cache.default' => 'array',
    ]);
    Cache::store('array')->flush();
    RateLimiter::clear('api-key-auth-failures:127.0.0.1');
    RateLimiter::clear('api-key-traffic:dashboard::guest');

    Route::get('/v1/__test/api-key-auth', static function (Request $request): JsonResponse {
        $apiKey = $request->attributes->get('api_key');

        return response()->json([
            'key_id' => $apiKey instanceof ApiKey ? $apiKey->public_id : null,
        ]);
    })->middleware(['api.key', 'api.scope:payments:read', 'throttle:api-key-traffic']);

    Route::get('/v1/__test/api-key-auth-no-scope', static fn (): JsonResponse => response()->json([
        'ok' => true,
    ]))->middleware(['api.key', 'api.scope', 'throttle:api-key-traffic']);

    Route::post('/v1/__test/api-key-auth', static function (Request $request): JsonResponse {
        return response()->json([
            'livemode' => $request->attributes->get('api_key_livemode'),
        ]);
    })->middleware(['api.key', 'api.scope:payments:write', 'throttle:api-key-traffic']);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function apiKeyTestMerchant(User $user, MerchantRole $role = MerchantRole::Owner): Merchant
{
    $merchant = Merchant::factory()->create();
    $merchant->users()->attach($user->getKey(), ['role' => $role->value]);

    return $merchant;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function apiKeyTestRecord(
    Merchant $merchant,
    User $creator,
    string $secret,
    array $overrides = [],
): ApiKey {
    $parts = explode('_', $secret, 3);

    if (count($parts) !== 3) {
        throw new RuntimeException('Invalid API key test secret.');
    }

    $prefix = $parts[0].'_'.$parts[1].'_';
    $configuredVersion = $overrides['pepper_version'] ?? 'v1';
    $version = is_string($configuredVersion) ? $configuredVersion : 'v1';
    $pepper = config('api_keys.peppers.'.$version);

    if (! is_string($pepper)) {
        throw new RuntimeException('Missing API key test pepper.');
    }

    return ApiKey::query()->create(array_merge([
        'public_id' => 'key_'.Str::random(32),
        'merchant_id' => $merchant->getKey(),
        'created_by' => $creator->getKey(),
        'name' => 'Test API key',
        'key_type' => $parts[0] === 'rk' ? 'restricted' : 'secret',
        'livemode' => $parts[1] === 'live',
        'lookup_prefix' => $prefix,
        'last_four' => substr($secret, -4),
        'secret_hash' => hash_hmac('sha256', $secret, $pepper),
        'pepper_version' => $version,
        'scopes' => ['*'],
        'last_used_at' => null,
        'expires_at' => null,
        'revoked_at' => null,
    ], $overrides));
}

/**
 * @return array{result: string, code?: string}
 */
function apiKeyIdempotencyChildResult(Process $process): array
{
    $decoded = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($decoded) || ! isset($decoded['result']) || ! is_string($decoded['result'])) {
        throw new RuntimeException('The API-key idempotency worker returned an invalid result.');
    }

    return $decoded;
}

it('creates a full key and reveals its secret only in the create response', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys';

    $created = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'create-full-key')
        ->postJson($path, [
            'name' => 'Production',
            'livemode' => true,
            'key_type' => 'secret',
        ]);

    /** @var TestResponse<Response> $created */
    $created->assertCreated()
        ->assertJsonPath('data.object', 'api_key')
        ->assertJsonPath('data.livemode', true)
        ->assertJsonPath('data.key_type', 'secret')
        ->assertJsonPath('data.scopes', ['*']);

    $secret = $created->json('data.secret');
    if (! is_string($secret)) {
        throw new RuntimeException('The API key create response did not contain its secret.');
    }

    $apiKey = ApiKey::query()->firstOrFail();
    $pepper = (string) config('api_keys.peppers.v1');

    expect($secret)->toBeString()
        ->and($secret)->toStartWith('sk_live_')
        ->and($apiKey->public_id)->toStartWith('key_')
        ->and($apiKey->lookup_prefix)->toBe('sk_live_')
        ->and($apiKey->last_four)->toBe(substr($secret, -4))
        ->and($apiKey->secret_hash)->toBe(hash_hmac('sha256', $secret, $pepper))
        ->and($apiKey->secret_hash)->not->toBe($secret);

    $listed = $this->actingAs($owner)->getJson($path);

    /** @var TestResponse<Response> $listed */
    $listed->assertOk()
        ->assertJsonMissingPath('data.0.secret');
    expect($listed->getContent())->not->toContain($secret);

    $revoked = $this->actingAs($owner)->deleteJson($path.'/'.$apiKey->public_id);

    /** @var TestResponse<Response> $revoked */
    $revoked->assertOk()
        ->assertJsonMissingPath('data.secret');
    expect($revoked->getContent())->not->toContain($secret);
});

it('requires explicit scopes when creating a restricted key', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys';

    $invalid = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'restricted-key-missing-scopes')
        ->postJson($path, [
            'name' => 'Restricted',
            'livemode' => false,
            'key_type' => 'restricted',
        ]);

    /** @var TestResponse<Response> $invalid */
    $invalid->assertUnprocessable()
        ->assertJsonPath('error.type', 'invalid_request_error')
        ->assertJsonPath('error.param', 'scopes');

    $created = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'restricted-key-with-scopes')
        ->postJson($path, [
            'name' => 'Restricted',
            'livemode' => false,
            'key_type' => 'restricted',
            'scopes' => ['payments:read'],
        ]);

    /** @var TestResponse<Response> $created */
    $created->assertCreated()
        ->assertJsonPath('data.key_type', 'restricted')
        ->assertJsonPath('data.scopes', ['payments:read']);

    expect($created->json('data.secret'))->toStartWith('rk_test_');
});

it('accepts supported restricted scopes and rejects unsupported scopes and wildcard', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys';

    $valid = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'supported-write-scope')
        ->postJson($path, [
            'name' => 'Write key',
            'livemode' => false,
            'key_type' => 'restricted',
            'scopes' => ['payments:write'],
        ]);

    /** @var TestResponse<Response> $valid */
    $valid->assertCreated()->assertJsonPath('data.scopes', ['payments:write']);

    foreach (['payments:admin', '*'] as $index => $scope) {
        $invalid = $this->actingAs($owner)
            ->withHeader('Idempotency-Key', 'unsupported-scope-'.$index)
            ->postJson($path, [
                'name' => 'Invalid restricted key',
                'livemode' => false,
                'key_type' => 'restricted',
                'scopes' => [$scope],
            ]);

        /** @var TestResponse<Response> $invalid */
        $invalid->assertUnprocessable()
            ->assertJsonPath('error.type', 'invalid_request_error');
    }

    expect(ApiKey::query()->count())->toBe(1);
});

it('allows owners to create live keys without a KYC gate', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);

    $response = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'owner-live-key')
        ->postJson('/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys', [
            'name' => 'Live key',
            'livemode' => true,
            'key_type' => 'secret',
        ]);

    /** @var TestResponse<Response> $response */
    $response->assertCreated()->assertJsonPath('data.livemode', true);
});

it('applies the existing API key management roles', function (): void {
    /** @var TestCase $this */
    $testCase = $this;
    foreach ([MerchantRole::Owner, MerchantRole::Admin, MerchantRole::Developer] as $index => $role) {
        $actor = User::factory()->create();
        $merchant = apiKeyTestMerchant($actor, $role);

        $response = $testCase->actingAs($actor)
            ->withHeader('Idempotency-Key', 'role-allowed-'.$index)
            ->postJson('/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys', [
                'name' => 'Role key',
                'livemode' => false,
                'key_type' => 'secret',
            ]);

        /** @var TestResponse<Response> $response */
        $response->assertCreated();
    }

    $viewer = User::factory()->create();
    $merchant = apiKeyTestMerchant($viewer, MerchantRole::Viewer);
    $denied = $testCase->actingAs($viewer)
        ->withHeader('Idempotency-Key', 'role-denied')
        ->postJson('/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys', [
            'name' => 'Denied key',
            'livemode' => true,
            'key_type' => 'secret',
        ]);

    /** @var TestResponse<Response> $denied */
    $denied->assertForbidden();
});

it('replays a create request without minting another key or storing plaintext', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys';
    $payload = ['name' => 'Replay key', 'livemode' => false, 'key_type' => 'secret'];

    $first = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'replay-create')
        ->postJson($path, $payload);
    $secret = $first->json('data.secret');
    if (! is_string($secret)) {
        throw new RuntimeException('The API key create response did not contain its secret.');
    }

    $replayed = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'replay-create')
        ->postJson($path, $payload);

    /** @var TestResponse<Response> $replayed */
    $replayed->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.id', $first->json('data.id'))
        ->assertJsonPath('data.secret', $secret);
    expect($first->headers->get('X-Request-Id'))->toBeString()
        ->and($replayed->headers->get('X-Request-Id'))->toBeString()
        ->and($replayed->headers->get('X-Request-Id'))->not->toBe($first->headers->get('X-Request-Id'));

    $record = DB::table('api_idempotency_records')->first();
    if ($record === null) {
        throw new RuntimeException('The API idempotency response was not stored.');
    }
    $savedBody = json_decode(
        Crypt::decryptString((string) $record->response_body),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    expect(ApiKey::query()->count())->toBe(1)
        ->and((string) $record->response_body)->not->toContain((string) $secret)
        ->and(data_get($savedBody, 'data.secret'))->toBe($secret);
});

it('rejects empty and non-JSON saved idempotency responses', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys';
    $requestPayload = ['name' => 'Broken replay', 'livemode' => false, 'key_type' => 'secret'];
    $canonicalPayloadHash = hash(
        'sha256',
        '{"key_type":"secret","livemode":false,"name":"Broken replay","scopes":["*"]}',
    );

    foreach (['', 'not-json'] as $index => $invalidBody) {
        $idempotencyKey = 'invalid-saved-response-'.$index;
        DB::table('api_idempotency_records')->insert([
            'merchant_id' => $merchant->getKey(),
            'livemode' => false,
            'method' => 'POST',
            'path' => 'v1/dashboard/merchants/'.$merchant->public_id.'/api-keys',
            'key_digest' => hash('sha256', $idempotencyKey),
            'payload_hash' => $canonicalPayloadHash,
            'status' => 'completed',
            'claim_token' => null,
            'lease_expires_at' => null,
            'response_status' => 201,
            'response_body' => Crypt::encryptString($invalidBody),
            'expires_at' => now()->addHours(24),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($owner)
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->postJson($path, $requestPayload);

        /** @var TestResponse<Response> $response */
        $response->assertInternalServerError()
            ->assertJsonPath('error.type', 'api_error')
            ->assertJsonPath('error.code', 'internal_error')
            ->assertHeader('X-Request-Id');
    }

    expect(ApiKey::query()->count())->toBe(0);
});

it('recovers a partial idempotency response with a saved status and body', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys';
    $idempotencyKey = 'partial-saved-response';
    $payload = ['name' => 'Recovered response', 'livemode' => false, 'key_type' => 'secret'];
    $body = ['data' => ['id' => 'key_saved-response', 'object' => 'api_key']];

    DB::table('api_idempotency_records')->insert([
        'merchant_id' => $merchant->getKey(),
        'livemode' => false,
        'method' => 'POST',
        'path' => 'v1/dashboard/merchants/'.$merchant->public_id.'/api-keys',
        'key_digest' => hash('sha256', $idempotencyKey),
        'payload_hash' => hash(
            'sha256',
            '{"key_type":"secret","livemode":false,"name":"Recovered response","scopes":["*"]}',
        ),
        'status' => 'in_progress',
        'claim_token' => (string) Str::uuid(),
        'lease_expires_at' => now()->addSeconds(30),
        'response_status' => 201,
        'response_body' => Crypt::encryptString(json_encode($body, JSON_THROW_ON_ERROR)),
        'expires_at' => now()->addHours(24),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $inProgress = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', $idempotencyKey)
        ->postJson($path, $payload);

    /** @var TestResponse<Response> $inProgress */
    $inProgress->assertConflict()
        ->assertJsonPath('error.code', 'idempotency_key_in_progress')
        ->assertHeader('X-Request-Id');
    expect(DB::table('api_idempotency_records')
        ->where('key_digest', hash('sha256', $idempotencyKey))
        ->value('status'))->toBe('in_progress');

    DB::table('api_idempotency_records')
        ->where('key_digest', hash('sha256', $idempotencyKey))
        ->update(['lease_expires_at' => now()->subSecond()]);

    $response = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', $idempotencyKey)
        ->postJson($path, $payload);

    /** @var TestResponse<Response> $response */
    $response->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertHeader('X-Request-Id')
        ->assertJsonPath('data.id', 'key_saved-response');

    expect(ApiKey::query()->count())->toBe(0)
        ->and(DB::table('api_idempotency_records')->value('status'))->toBe('completed');
});

it('rejects an idempotency key reused with a different payload', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys';

    $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'mismatched-create')
        ->postJson($path, ['name' => 'First', 'livemode' => false, 'key_type' => 'secret'])
        ->assertCreated();

    $response = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'mismatched-create')
        ->postJson($path, ['name' => 'Second', 'livemode' => false, 'key_type' => 'secret']);

    /** @var TestResponse<Response> $response */
    $response->assertConflict()
        ->assertJsonPath('error.type', 'idempotency_error')
        ->assertJsonPath('error.code', 'idempotency_key_mismatch');

    expect(ApiKey::query()->count())->toBe(1);
});

it('replays a rotation request without creating another replacement key', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $oldKey = apiKeyTestRecord($merchant, $owner, 'sk_test_original-secret-4242');
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys/'.$oldKey->public_id.'/rotate';

    $first = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'replay-rotate')
        ->postJson($path, ['immediate' => false]);
    $secret = $first->json('data.secret');
    if (! is_string($secret)) {
        throw new RuntimeException('The API key rotate response did not contain its secret.');
    }

    $replayed = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'replay-rotate')
        ->postJson($path, ['immediate' => false]);

    /** @var TestResponse<Response> $replayed */
    $replayed->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.id', $first->json('data.id'))
        ->assertJsonPath('data.secret', $secret);

    $refreshedOldKey = $oldKey->fresh() ?? throw new RuntimeException('The rotated API key could not be reloaded.');
    expect(ApiKey::query()->count())->toBe(2)
        ->and($refreshedOldKey->expires_at)->not->toBeNull()
        ->and($refreshedOldKey->revoked_at)->toBeNull();
});

it('rejects an in-progress idempotency key and recovers a stale claim', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys';

    DB::table('api_idempotency_records')->insert([
        'merchant_id' => $merchant->getKey(),
        'livemode' => false,
        'method' => 'POST',
        'path' => 'v1/dashboard/merchants/'.$merchant->public_id.'/api-keys',
        'key_digest' => hash('sha256', 'active-claim'),
        'payload_hash' => hash(
            'sha256',
            '{"key_type":"secret","livemode":false,"name":"Claim","scopes":["*"]}',
        ),
        'status' => 'in_progress',
        'claim_token' => (string) Str::uuid(),
        'lease_expires_at' => now()->addSeconds(30),
        'response_status' => null,
        'response_body' => null,
        'expires_at' => now()->addHours(24),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $active = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'active-claim')
        ->postJson($path, ['name' => 'Claim', 'livemode' => false, 'key_type' => 'secret']);

    /** @var TestResponse<Response> $active */
    $active->assertConflict()
        ->assertJsonPath('error.code', 'idempotency_key_in_progress');

    DB::table('api_idempotency_records')
        ->where('key_digest', hash('sha256', 'active-claim'))
        ->update(['lease_expires_at' => now()->subSecond()]);

    $recovered = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'active-claim')
        ->postJson($path, ['name' => 'Claim', 'livemode' => false, 'key_type' => 'secret']);

    /** @var TestResponse<Response> $recovered */
    $recovered->assertCreated();
    expect(ApiKey::query()->count())->toBe(1);
});

it('creates one key when matching requests race on the same idempotency key', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    commitApiKeyFixtureTransaction();

    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'paymesh-api-key-race-'.Str::random(16);
    mkdir($directory);
    $release = $directory.DIRECTORY_SEPARATOR.'release';
    $firstReady = $directory.DIRECTORY_SEPARATOR.'first-ready';
    $secondReady = $directory.DIRECTORY_SEPARATOR.'second-ready';
    $payload = json_encode([
        'name' => 'Concurrent key',
        'livemode' => false,
        'key_type' => 'secret',
        'scopes' => ['*'],
    ], JSON_THROW_ON_ERROR);
    $workers = [];

    foreach ([$firstReady, $secondReady] as $readyPath) {
        $worker = new Process([
            PHP_BINARY,
            __DIR__.'/../Support/run_api_key_idempotency_action.php',
            (string) $owner->getKey(),
            $merchant->public_id,
            'parallel-create',
            $payload,
            $readyPath,
            $release,
        ]);
        $worker->setTimeout(60);
        $workers[] = $worker;
    }

    try {
        foreach ($workers as $worker) {
            $worker->start();
        }

        while (! file_exists($firstReady) || ! file_exists($secondReady)) {
            foreach ($workers as $worker) {
                if (! $worker->isRunning()) {
                    throw new RuntimeException($worker->getErrorOutput().$worker->getOutput());
                }
            }

            usleep(1000);
        }

        touch($release);

        foreach ($workers as $worker) {
            $worker->wait();
            if (! $worker->isSuccessful()) {
                throw new RuntimeException($worker->getErrorOutput().$worker->getOutput());
            }
        }

        $results = array_map('apiKeyIdempotencyChildResult', $workers);
    } finally {
        foreach ([$firstReady, $secondReady, $release] as $path) {
            @unlink($path);
        }
        @rmdir($directory);
    }

    $completedCount = count(array_filter(
        $results,
        static fn (array $result): bool => $result['result'] === 'completed',
    ));
    $otherResults = array_values(array_filter(
        $results,
        static fn (array $result): bool => $result['result'] !== 'completed',
    ));
    $otherResult = $otherResults[0] ?? throw new RuntimeException('The concurrent API key request had no result.');

    expect(count($results))->toBe(2)
        ->and($completedCount)->toBe(1)
        ->and(in_array($otherResult['result'], ['in_progress', 'replayed'], true))->toBeTrue()
        ->and(DB::table('api_keys')->where('merchant_id', $merchant->getKey())->count())
        ->toBe(1);

    DB::table('api_idempotency_records')->where('merchant_id', $merchant->getKey())->delete();
    DB::table('api_keys')->where('merchant_id', $merchant->getKey())->delete();
    DB::table('merchant_user')->where('merchant_id', $merchant->getKey())->delete();
    DB::table('merchants')->where('id', $merchant->getKey())->delete();
    DB::table('users')->where('id', $owner->getKey())->delete();
});

it('returns an in-progress conflict while a matching idempotent operation is running', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    commitApiKeyFixtureTransaction();

    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'paymesh-api-key-in-progress-'.Str::random(16);
    mkdir($directory);
    $startRelease = $directory.DIRECTORY_SEPARATOR.'start-release';
    $operationStarted = $directory.DIRECTORY_SEPARATOR.'operation-started';
    $operationRelease = $directory.DIRECTORY_SEPARATOR.'operation-release';
    $ready = $directory.DIRECTORY_SEPARATOR.'ready';
    $payload = json_encode([
        'name' => 'Held key',
        'livemode' => false,
        'key_type' => 'secret',
        'scopes' => ['*'],
    ], JSON_THROW_ON_ERROR);
    $worker = new Process([
        PHP_BINARY,
        __DIR__.'/../Support/run_api_key_idempotency_action.php',
        (string) $owner->getKey(),
        $merchant->public_id,
        'parallel-held-create',
        $payload,
        $ready,
        $startRelease,
        $operationStarted,
        $operationRelease,
    ]);
    $worker->setTimeout(60);

    try {
        $worker->start();
        while (! file_exists($ready) && $worker->isRunning()) {
            usleep(1000);
        }
        if (! file_exists($ready)) {
            throw new RuntimeException($worker->getErrorOutput().$worker->getOutput());
        }

        touch($startRelease);
        while (! file_exists($operationStarted) && $worker->isRunning()) {
            usleep(1000);
        }
        if (! file_exists($operationStarted)) {
            throw new RuntimeException($worker->getErrorOutput().$worker->getOutput());
        }

        $concurrent = $this->actingAs($owner)
            ->withHeader('Idempotency-Key', 'parallel-held-create')
            ->postJson(
                '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys',
                ['name' => 'Held key', 'livemode' => false, 'key_type' => 'secret'],
            );

        /** @var TestResponse<Response> $concurrent */
        $concurrent->assertConflict()
            ->assertJsonPath('error.type', 'idempotency_error')
            ->assertJsonPath('error.code', 'idempotency_key_in_progress')
            ->assertHeader('X-Request-Id');

        touch($operationRelease);
        $worker->wait();
        if (! $worker->isSuccessful()) {
            throw new RuntimeException($worker->getErrorOutput().$worker->getOutput());
        }
    } finally {
        if (! file_exists($operationRelease)) {
            touch($operationRelease);
        }
        if ($worker->isRunning()) {
            $worker->wait();
        }
        foreach ([$startRelease, $operationStarted, $operationRelease, $ready] as $path) {
            @unlink($path);
        }
        @rmdir($directory);
    }

    expect(DB::table('api_keys')->where('merchant_id', $merchant->getKey())->count())->toBe(1);

    DB::table('api_idempotency_records')->where('merchant_id', $merchant->getKey())->delete();
    DB::table('api_keys')->where('merchant_id', $merchant->getKey())->delete();
    DB::table('merchant_user')->where('merchant_id', $merchant->getKey())->delete();
    DB::table('merchants')->where('id', $merchant->getKey())->delete();
    DB::table('users')->where('id', $owner->getKey())->delete();
});

function commitApiKeyFixtureTransaction(): void
{
    $connection = DB::connection();
    if ($connection->transactionLevel() > 0) {
        $connection->commit();
    }
}

it('rotates a key with a 24-hour overlap and rejects expired or revoked keys', function (): void {
    /** @var TestCase $this */
    Carbon::setTestNow('2027-01-01 12:00:00 UTC');
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $oldKey = apiKeyTestRecord($merchant, $owner, 'sk_test_grace-key-0001');
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys/'.$oldKey->public_id.'/rotate';

    $rotated = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'grace-rotate')
        ->postJson($path, []);

    /** @var TestResponse<Response> $rotated */
    $rotated->assertCreated()
        ->assertJsonPath('data.livemode', false);
    $refreshedOldKey = $oldKey->fresh() ?? throw new RuntimeException('The rotated API key could not be reloaded.');
    expect($refreshedOldKey->expires_at?->toDateTimeString())->toBe('2027-01-02 12:00:00');

    $revokedKey = apiKeyTestRecord($merchant, $owner, 'sk_test_revoked-key-0002', [
        'revoked_at' => now(),
    ]);
    $expiredKey = apiKeyTestRecord($merchant, $owner, 'sk_test_expired-key-0003', [
        'expires_at' => now()->subSecond(),
    ]);

    foreach ([$revokedKey, $expiredKey] as $inactiveKey) {
        $response = $this->actingAs($owner)
            ->withHeader('Idempotency-Key', 'inactive-'.$inactiveKey->public_id)
            ->postJson(
                '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys/'.$inactiveKey->public_id.'/rotate',
                [],
            );

        /** @var TestResponse<Response> $response */
        $response->assertConflict()
            ->assertJsonPath('error.code', 'api_key_not_active');
    }
});

it('revokes a key immediately and keeps repeated revocation safe', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $secret = 'sk_test_revoke-key-9876';
    $key = apiKeyTestRecord($merchant, $owner, $secret);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys/'.$key->public_id;

    $first = $this->actingAs($owner)->deleteJson($path);
    $again = $this->actingAs($owner)->deleteJson($path);

    /** @var TestResponse<Response> $first */
    /** @var TestResponse<Response> $again */
    $first->assertOk()->assertJsonMissingPath('data.secret');
    $again->assertOk()->assertJsonMissingPath('data.secret');
    $refreshedKey = $key->fresh() ?? throw new RuntimeException('The revoked API key could not be reloaded.');
    expect($refreshedKey->revoked_at)->not->toBeNull();

    $auth = $this->getJson('/v1/__test/api-key-auth?livemode=false', [
        'Authorization' => 'Bearer '.$secret,
    ]);

    /** @var TestResponse<Response> $auth */
    $auth->assertUnauthorized();
});

it('lists keys with stable internal ID tie-breaking and public ID cursors', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $keys = [];

    foreach (['sk_test_list-0001', 'sk_test_list-0002', 'sk_test_list-0003'] as $secret) {
        $keys[] = apiKeyTestRecord($merchant, $owner, $secret);
    }

    ApiKey::query()->whereIn('id', collect($keys)->map(
        static fn (ApiKey $apiKey): int => (int) $apiKey->getKey(),
    ))->update(['created_at' => '2027-01-01 00:00:00']);

    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys';
    $firstPage = $this->actingAs($owner)->getJson($path.'?limit=2');

    /** @var TestResponse<Response> $firstPage */
    $firstPage->assertOk()
        ->assertJsonPath('object', 'list')
        ->assertJsonPath('has_more', true)
        ->assertJsonMissingPath('data.0.secret');
    expect($firstPage->json('data.0.id'))->toBe($keys[2]->public_id)
        ->and($firstPage->json('data.1.id'))->toBe($keys[1]->public_id);

    $next = $this->actingAs($owner)->getJson($path.'?limit=2&starting_after='.$keys[1]->public_id);

    /** @var TestResponse<Response> $next */
    $next->assertOk()->assertJsonPath('has_more', false);
    expect($next->json('data.0.id'))->toBe($keys[0]->public_id);

    $previous = $this->actingAs($owner)->getJson($path.'?limit=2&ending_before='.$keys[1]->public_id);

    /** @var TestResponse<Response> $previous */
    $previous->assertOk()->assertJsonPath('has_more', false);
    expect($previous->json('data.0.id'))->toBe($keys[2]->public_id);
});

it('sets has_more for ending_before pages with additional newer keys', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $keys = [];

    foreach (['sk_test_ending-before-0001', 'sk_test_ending-before-0002', 'sk_test_ending-before-0003'] as $secret) {
        $keys[] = apiKeyTestRecord($merchant, $owner, $secret);
    }

    ApiKey::query()->whereIn('id', collect($keys)->map(
        static fn (ApiKey $apiKey): int => (int) $apiKey->getKey(),
    ))->update(['created_at' => '2027-01-01 00:00:00']);

    $response = $this->actingAs($owner)->getJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys?limit=1&ending_before='.$keys[0]->public_id,
    );

    /** @var TestResponse<Response> $response */
    $response->assertOk()
        ->assertJsonPath('has_more', true)
        ->assertJsonPath('data.0.id', $keys[1]->public_id);
});

it('returns a D-012 invalid cursor error for an unknown API key cursor', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $response = $this->actingAs($owner)->getJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys?starting_after=key_missing',
    );

    /** @var TestResponse<Response> $response */
    $response->assertBadRequest()
        ->assertJson([
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'invalid_cursor',
                'message' => 'The pagination cursor is invalid.',
                'param' => 'starting_after',
            ],
        ])
        ->assertHeader('X-Request-Id');
});

it('rejects conflicting API key cursors and invalid list limits', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys';

    $conflict = $this->actingAs($owner)->getJson($path.'?starting_after=key_a&ending_before=key_b');
    $limit = $this->actingAs($owner)->getJson($path.'?limit=101');

    /** @var TestResponse<Response> $conflict */
    /** @var TestResponse<Response> $limit */
    $conflict->assertUnprocessable()->assertJsonPath('error.type', 'invalid_request_error');
    $limit->assertUnprocessable()->assertJsonPath('error.param', 'limit');
});

it('authenticates all matching prefix candidates with the configured pepper', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $firstSecret = 'sk_test_wrong-candidate-4242';
    $matchingSecret = 'sk_test_matching-candidate-4242';
    $first = apiKeyTestRecord($merchant, $owner, $firstSecret);
    $matching = apiKeyTestRecord($merchant, $owner, $matchingSecret);
    $response = $this->getJson('/v1/__test/api-key-auth?livemode=false', [
        'Authorization' => 'Bearer '.$matchingSecret,
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertOk()->assertJsonPath('key_id', $matching->public_id);
    $refreshedKey = $matching->fresh() ?? throw new RuntimeException('The authenticated API key could not be reloaded.');
    expect($first->lookup_prefix)->toBe($matching->lookup_prefix)
        ->and($first->last_four)->toBe($matching->last_four)
        ->and($refreshedKey->last_used_at)->not->toBeNull();
});

it('skips an API key candidate whose pepper version is not configured', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $first = apiKeyTestRecord($merchant, $owner, 'sk_test_missing-pepper-4242');
    DB::table('api_keys')->where('id', $first->getKey())->update(['pepper_version' => 'retired-v0']);
    $matching = apiKeyTestRecord($merchant, $owner, 'sk_test_valid-pepper-4242');
    $contexts = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$contexts): void {
        if ($event->message === 'api_key.pepper_version_missing') {
            $contexts[] = $event->context;
        }
    });

    $response = $this->getJson('/v1/__test/api-key-auth?livemode=false', [
        'Authorization' => 'Bearer sk_test_valid-pepper-4242',
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertOk()->assertJsonPath('key_id', $matching->public_id);
    expect($contexts)->toHaveCount(1)
        ->and($contexts[0])->toMatchArray([
            'key_public_id' => $first->public_id,
            'pepper_version' => 'retired-v0',
        ])
        ->and(json_encode($contexts[0], JSON_THROW_ON_ERROR))
        ->not->toContain('sk_test_valid-pepper-4242');
});

it('verifies existing keys with their recorded pepper version', function (): void {
    /** @var TestCase $this */
    config([
        'api_keys.current_pepper_version' => 'v2',
        'api_keys.peppers' => [
            'v1' => 'previous-api-key-pepper',
            'v2' => 'current-api-key-pepper',
        ],
    ]);
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $secret = 'rk_test_old-pepper-3131';
    $key = apiKeyTestRecord($merchant, $owner, $secret, [
        'key_type' => 'restricted',
        'scopes' => ['payments:read'],
        'pepper_version' => 'v1',
    ]);

    $response = $this->getJson('/v1/__test/api-key-auth?livemode=false', [
        'Authorization' => 'Bearer '.$secret,
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertOk()->assertJsonPath('key_id', $key->public_id);
});

it('rejects mode mismatches and unresolved livemode context', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $secret = 'sk_test_mode-check-5151';
    apiKeyTestRecord($merchant, $owner, $secret);

    $mismatch = $this->getJson('/v1/__test/api-key-auth?livemode=true', [
        'Authorization' => 'Bearer '.$secret,
    ]);
    $missing = $this->getJson('/v1/__test/api-key-auth', [
        'Authorization' => 'Bearer '.$secret,
    ]);

    /** @var TestResponse<Response> $mismatch */
    /** @var TestResponse<Response> $missing */
    $mismatch->assertForbidden()
        ->assertJsonPath('error.type', 'permission_error')
        ->assertJsonPath('error.code', 'permission_denied');
    $missing->assertUnprocessable()
        ->assertJsonPath('error.type', 'invalid_request_error')
        ->assertJsonPath('error.param', 'livemode');
});

it('resolves livemode from the request body on collection routes', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $secret = 'sk_test_body-livemode-2222';
    apiKeyTestRecord($merchant, $owner, $secret);

    $response = $this->postJson('/v1/__test/api-key-auth', [
        'livemode' => false,
    ], [
        'Authorization' => 'Bearer '.$secret,
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertOk()->assertJsonPath('livemode', false);
});

it('fails closed when the key does not have the route scope', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $secret = 'rk_test_read-only-6262';
    apiKeyTestRecord($merchant, $owner, $secret, [
        'key_type' => 'restricted',
        'scopes' => ['payments:read'],
    ]);

    $allowed = $this->getJson('/v1/__test/api-key-auth?livemode=false', [
        'Authorization' => 'Bearer '.$secret,
    ]);
    $missingScope = $this->getJson('/v1/__test/api-key-auth-no-scope?livemode=false', [
        'Authorization' => 'Bearer '.$secret,
    ]);

    /** @var TestResponse<Response> $allowed */
    /** @var TestResponse<Response> $missingScope */
    $allowed->assertOk();
    $missingScope->assertForbidden()->assertJsonPath('error.code', 'permission_denied');
});

it('audits invalid expired and revoked keys without logging credentials or hashes', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $expiredSecret = 'sk_test_expired-audit-7373';
    $revokedSecret = 'rk_test_revoked-audit-8484';
    $expired = apiKeyTestRecord($merchant, $owner, $expiredSecret, [
        'expires_at' => now()->subSecond(),
    ]);
    $revoked = apiKeyTestRecord($merchant, $owner, $revokedSecret, [
        'key_type' => 'restricted',
        'revoked_at' => now(),
    ]);
    $contexts = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$contexts): void {
        if ($event->message === 'api_key.authentication_failed') {
            $contexts[] = $event->context;
        }
    });

    $unknownSecret = 'sk_test_unknown-audit-9595';
    $unknown = $this->getJson('/v1/__test/api-key-auth?livemode=false', [
        'Authorization' => 'Bearer '.$unknownSecret,
    ]);
    $expiredResponse = $this->getJson('/v1/__test/api-key-auth?livemode=false', [
        'Authorization' => 'Bearer '.$expiredSecret,
    ]);
    $revokedResponse = $this->getJson('/v1/__test/api-key-auth?livemode=false', [
        'Authorization' => 'Bearer '.$revokedSecret,
    ]);

    /** @var TestResponse<Response> $unknown */
    /** @var TestResponse<Response> $expiredResponse */
    /** @var TestResponse<Response> $revokedResponse */
    $unknown->assertUnauthorized();
    $expiredResponse->assertUnauthorized();
    $revokedResponse->assertUnauthorized();

    expect($contexts)->toHaveCount(3)
        ->and($contexts[0]['key_public_id'])->toBeNull()
        ->and($contexts[0]['merchant_public_id'])->toBeNull()
        ->and($contexts[0]['livemode'])->toBeFalse()
        ->and($contexts[1]['key_public_id'])->toBe($expired->public_id)
        ->and($contexts[2]['key_public_id'])->toBe($revoked->public_id);

    foreach ($contexts as $context) {
        $contextJson = json_encode($context, JSON_THROW_ON_ERROR);

        expect($context)
            ->toHaveKeys([
                'key_public_id',
                'merchant_public_id',
                'livemode',
                'request_id',
                'route',
                'timestamp_utc',
            ])
            ->and($contextJson)->not->toContain($unknownSecret)
            ->and($contextJson)->not->toContain($expiredSecret)
            ->and($contextJson)->not->toContain($revokedSecret);
    }
});

it('limits failed API key authentication by IP and returns retry and request IDs', function (): void {
    /** @var TestCase $this */
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->getJson('/v1/__test/api-key-auth?livemode=false', [
            'Authorization' => 'Bearer sk_test_invalid-token-0000',
        ])->assertUnauthorized();
    }

    $limited = $this->getJson('/v1/__test/api-key-auth?livemode=false', [
        'Authorization' => 'Bearer sk_test_invalid-token-0000',
    ]);

    /** @var TestResponse<Response> $limited */
    $limited->assertStatus(429)
        ->assertExactJson([
            'error' => [
                'type' => 'rate_limit_error',
                'code' => 'rate_limit_exceeded',
                'message' => 'Too many requests. Please try again later.',
                'param' => null,
            ],
        ])
        ->assertHeader('Retry-After')
        ->assertHeader('X-Request-Id');
});

it('limits dashboard API key mutations per merchant and actor', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $otherMerchant = apiKeyTestMerchant($owner);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys';

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->actingAs($owner)
            ->withHeader('Idempotency-Key', 'mutation-limit-'.$attempt)
            ->postJson($path, [
                'name' => 'Rate key '.$attempt,
                'livemode' => false,
                'key_type' => 'secret',
            ])->assertCreated();
    }

    $limited = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'mutation-limit-exceeded')
        ->postJson($path, [
            'name' => 'Rate limited key',
            'livemode' => false,
            'key_type' => 'secret',
        ]);

    /** @var TestResponse<Response> $limited */
    $limited->assertStatus(429)->assertHeader('Retry-After')->assertHeader('X-Request-Id');

    $otherMerchantResponse = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'mutation-limit-other-merchant')
        ->postJson('/v1/dashboard/merchants/'.$otherMerchant->public_id.'/api-keys', [
            'name' => 'Other merchant key',
            'livemode' => false,
            'key_type' => 'secret',
        ]);

    /** @var TestResponse<Response> $otherMerchantResponse */
    $otherMerchantResponse->assertCreated();
});

it('limits dashboard key lists per merchant and actor', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/api-keys';

    for ($attempt = 0; $attempt < 60; $attempt++) {
        $this->actingAs($owner)->getJson($path)->assertOk();
    }

    $limited = $this->actingAs($owner)->getJson($path);

    /** @var TestResponse<Response> $limited */
    $limited->assertStatus(429)->assertHeader('Retry-After')->assertHeader('X-Request-Id');

    $otherMerchant = apiKeyTestMerchant($owner);
    $otherMerchantResponse = $this->actingAs($owner)->getJson(
        '/v1/dashboard/merchants/'.$otherMerchant->public_id.'/api-keys',
    );

    /** @var TestResponse<Response> $otherMerchantResponse */
    $otherMerchantResponse->assertOk();
});

it('limits API key-authenticated traffic per key and merchant', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $secret = 'sk_test_traffic-limit-1010';
    apiKeyTestRecord($merchant, $owner, $secret);
    $headers = ['Authorization' => 'Bearer '.$secret];

    for ($attempt = 0; $attempt < 60; $attempt++) {
        $this->getJson('/v1/__test/api-key-auth?livemode=false', $headers)->assertOk();
    }

    $limited = $this->getJson('/v1/__test/api-key-auth?livemode=false', $headers);

    /** @var TestResponse<Response> $limited */
    $limited->assertStatus(429)->assertHeader('Retry-After')->assertHeader('X-Request-Id');

    $otherSecret = 'sk_test_other-traffic-limit-1212';
    apiKeyTestRecord($merchant, $owner, $otherSecret);
    $otherKeyResponse = $this->getJson('/v1/__test/api-key-auth?livemode=false', [
        'Authorization' => 'Bearer '.$otherSecret,
    ]);

    /** @var TestResponse<Response> $otherKeyResponse */
    $otherKeyResponse->assertOk();
});

it('does not update last_used_at on every concurrent key-authenticated request', function (): void {
    /** @var TestCase $this */
    Carbon::setTestNow('2027-01-01 12:00:00 UTC');
    $owner = User::factory()->create();
    $merchant = apiKeyTestMerchant($owner);
    $secret = 'sk_test_last-used-throttle-1111';
    $key = apiKeyTestRecord($merchant, $owner, $secret);
    $headers = ['Authorization' => 'Bearer '.$secret];

    $this->getJson('/v1/__test/api-key-auth?livemode=false', $headers)->assertOk();
    $firstLoadedKey = $key->fresh() ?? throw new RuntimeException('The API key could not be reloaded.');
    $firstLastUsedAt = $firstLoadedKey->last_used_at;
    Carbon::setTestNow('2027-01-01 12:00:30 UTC');

    $this->getJson('/v1/__test/api-key-auth?livemode=false', $headers)->assertOk();

    $secondLoadedKey = $key->fresh();
    expect($secondLoadedKey->last_used_at?->toDateTimeString())
        ->toBe($firstLastUsedAt?->toDateTimeString());
});
