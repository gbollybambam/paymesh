<?php

declare(strict_types=1);

use App\Auth\DashboardVerifyEmail;
use App\Jobs\Dashboard\SendDashboardPasswordResetEmail;
use App\Jobs\Dashboard\SendDashboardVerificationEmail;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withHeader('Origin', 'http://localhost')
        ->withHeader('Sec-Fetch-Site', 'same-origin')
        ->withServerVariables([
            'REMOTE_ADDR' => sprintf('198.51.%d.%d', random_int(1, 254), random_int(1, 254)),
        ]);
});

it('allows credentialed dashboard-origin requests and exposes the request id', function (): void {
    /** @var TestCase $this */
    config(['app.dashboard_url' => 'http://dashboard.example.test']);
    config(['cors.allowed_origins' => [
        'http://dashboard.example.test',
        'https://dashboard-alt.example.test',
    ]]);

    $response = $this->withHeader('Origin', 'http://dashboard.example.test')
        ->withHeader('Access-Control-Request-Method', 'POST')
        ->options('/v1/dashboard/auth/login');

    /** @var TestResponse<Response> $response */
    $response->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', 'http://dashboard.example.test')
        ->assertHeader('Access-Control-Allow-Credentials', 'true')
        ->assertHeader('X-Request-Id');

    $actualResponse = $this->withHeader('Origin', 'http://dashboard.example.test')
        ->postJson('/v1/dashboard/auth/login', [
            'email' => 'invalid@example.test',
            'password' => 'incorrect password',
        ]);

    /** @var TestResponse<Response> $actualResponse */
    $actualResponse->assertUnauthorized()
        ->assertHeader('Access-Control-Allow-Origin', 'http://dashboard.example.test')
        ->assertHeader('Access-Control-Expose-Headers', 'X-Request-Id');

    $alternateOrigin = $this->withHeader('Origin', 'https://dashboard-alt.example.test')
        ->options('/v1/dashboard/auth/login');

    /** @var TestResponse<Response> $alternateOrigin */
    $alternateOrigin->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', 'https://dashboard-alt.example.test');
});

it('includes additional dashboard origins in CORS and Sanctum stateful domains', function (): void {
    /** @var TestCase $this */
    $previousEnvironment = $_ENV;
    $previousServer = $_SERVER;
    $_ENV['DASHBOARD_URL'] = 'https://dashboard.example.test///';
    $_SERVER['DASHBOARD_URL'] = 'https://dashboard.example.test///';
    $_ENV['DASHBOARD_ADDITIONAL_ORIGINS'] = ' https://dashboard-alt.example.test:3443/ , http://localhost:3001/// ';
    $_SERVER['DASHBOARD_ADDITIONAL_ORIGINS'] = ' https://dashboard-alt.example.test:3443/ , http://localhost:3001/// ';

    try {
        /** @var array{allowed_origins: list<string>} $cors */
        $cors = require base_path('config/cors.php');
        /** @var array{stateful: list<string>} $sanctum */
        $sanctum = require base_path('config/sanctum.php');

        expect($cors['allowed_origins'])->toContain(
            'https://dashboard.example.test',
            'https://dashboard-alt.example.test:3443',
            'http://localhost:3001',
        )->and($sanctum['stateful'])->toContain(
            'dashboard.example.test',
            'dashboard-alt.example.test:3443',
            'localhost:3001',
        );
    } finally {
        $_ENV = $previousEnvironment;
        $_SERVER = $previousServer;
    }
});

it('registers a merchant and user together and stages verification without inline mail', function (): void {
    /** @var TestCase $this */
    Notification::fake();
    Bus::fake();

    $response = $this->postJson('/v1/dashboard/auth/register', [
        'name' => 'A Merchant',
        'merchant_name' => 'A Merchant Limited',
        'email' => 'owner@example.test',
        'password' => 'a long password with unicode é',
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertOk()
        ->assertExactJson(['message' => 'If the email can be registered, check your inbox for next steps.']);

    $user = User::query()->where('email', 'owner@example.test')->firstOrFail();
    $outboxRow = DB::table('email_outbox')->where('user_id', $user->id)->first();

    if ($outboxRow === null) {
        $this->fail('The verification email was not staged.');
    }

    expect($user->public_id)->toStartWith('usr_')
        ->and($user->email_verified_at)->toBeNull()
        ->and(DB::table('merchant_user')->where('user_id', $user->id)->count())->toBe(1)
        ->and(DB::table('merchants')
            ->join('merchant_user', 'merchant_user.merchant_id', '=', 'merchants.id')
            ->where('merchant_user.user_id', $user->id)
            ->value('merchants.public_id'))->toStartWith('mer_')
        ->and($outboxRow->idempotency_key)->toBe('verify_email:'.$user->id)
        ->and($outboxRow->job_type)->toBe('dashboard.verify_email')
        ->and(json_decode($outboxRow->payload, true, 512, JSON_THROW_ON_ERROR))
        ->toBe(['user_public_id' => $user->public_id])
        ->and($outboxRow->dispatched_at)->toBeNull()
        ->and($outboxRow->sent_at)->toBeNull();

    Notification::assertNothingSent();
    Bus::assertNothingDispatched();

    $response->assertHeader('X-Request-Id');
});

it('returns the same neutral response for duplicate registration without creating another merchant', function (): void {
    /** @var TestCase $this */
    Notification::fake();

    $payload = [
        'name' => 'Owner',
        'merchant_name' => 'Owner Ltd',
        'email' => 'duplicate@example.test',
        'password' => 'a long password with unicode é',
    ];

    $first = $this->postJson('/v1/dashboard/auth/register', $payload);
    $second = $this->postJson('/v1/dashboard/auth/register', $payload);

    /** @var TestResponse<Response> $first */
    /** @var TestResponse<Response> $second */
    $first->assertOk();
    $second->assertOk()->assertExactJson($first->json());

    expect(User::query()->where('email', $payload['email'])->count())->toBe(1)
        ->and(DB::table('merchants')->count())->toBe(1)
        ->and(DB::table('email_outbox')->count())->toBe(1);
});

it('rejects passwords outside the length policy without creating an account', function (): void {
    /** @var TestCase $this */
    $response = $this->postJson('/v1/dashboard/auth/register', [
        'name' => 'Owner',
        'merchant_name' => 'Owner Ltd',
        'email' => 'short-password@example.test',
        'password' => 'short-password',
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertUnprocessable()
        ->assertJsonPath('error.type', 'invalid_request_error')
        ->assertJsonPath('error.code', 'invalid_request')
        ->assertJsonPath('error.param', 'password')
        ->assertHeader('X-Request-Id');

    expect(User::query()->where('email', 'short-password@example.test')->exists())->toBeFalse();
});

it('accepts a 128-character unicode password longer than 72 bytes', function (): void {
    /** @var TestCase $this */
    Notification::fake();
    config(['hashing.driver' => 'argon2id']);
    $password = str_repeat('é', 128);

    $response = $this->postJson('/v1/dashboard/auth/register', [
        'name' => 'Owner',
        'merchant_name' => 'Owner Ltd',
        'email' => 'unicode-password@example.test',
        'password' => $password,
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertOk();

    $user = User::query()->where('email', 'unicode-password@example.test')->firstOrFail();

    expect($user->getAuthPassword())->toStartWith('$argon2id$');
});

it('rejects registration passwords longer than 128 characters without truncating them', function (): void {
    /** @var TestCase $this */
    $response = $this->postJson('/v1/dashboard/auth/register', [
        'name' => 'Owner',
        'merchant_name' => 'Owner Ltd',
        'email' => 'long-password@example.test',
        'password' => str_repeat('x', 129),
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertUnprocessable()
        ->assertJsonPath('error.param', 'password');

    expect(User::query()->where('email', 'long-password@example.test')->exists())->toBeFalse();
});

it('limits registration to five attempts per ip with the D-012 rate limit error', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    Notification::fake();

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/v1/dashboard/auth/register', [
            'name' => 'Owner',
            'merchant_name' => 'Owner Ltd',
            'email' => "register-{$attempt}@example.test",
            'password' => 'a long password with unicode é',
        ])->assertOk();
    }

    $response = $this->postJson('/v1/dashboard/auth/register', [
        'name' => 'Owner',
        'merchant_name' => 'Owner Ltd',
        'email' => 'register-6@example.test',
        'password' => 'a long password with unicode é',
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertTooManyRequests()
        ->assertExactJson([
            'error' => [
                'type' => 'rate_limit_error',
                'code' => 'rate_limit_exceeded',
                'message' => 'Too many requests. Please try again later.',
                'param' => null,
            ],
        ])
        ->assertHeader('X-Request-Id');
});

it('logs in a verified user with an authenticated cookie session', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create([
        'name' => 'Owner',
        'email' => 'login@example.test',
        'password' => 'a long password with unicode é',
        'email_verified_at' => now(),
    ]);
    $session = session();
    $previousSessionId = $session->getId();

    $response = $this->postJson('/v1/dashboard/auth/login', [
        'email' => $user->email,
        'password' => 'a long password with unicode é',
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertOk()->assertExactJson(['authenticated' => true]);
    $this->assertAuthenticatedAs($user);
    expect($session->getId())->not->toBe($previousSessionId);
    $response->assertHeader('X-Request-Id');
});

it('uses the same generic login error for unknown, disabled, unverified, and wrong-password accounts', function (): void {
    /** @var TestCase $this */
    $verified = User::factory()->create([
        'name' => 'Owner',
        'email' => 'wrong-password@example.test',
        'password' => 'a long password with unicode é',
        'email_verified_at' => now(),
    ]);
    $disabled = User::factory()->create([
        'name' => 'Disabled',
        'email' => 'disabled@example.test',
        'password' => 'a long password with unicode é',
        'email_verified_at' => now(),
        'disabled_at' => now(),
    ]);
    $unverified = User::factory()->create([
        'name' => 'Unverified',
        'email' => 'unverified@example.test',
        'password' => 'a long password with unicode é',
        'email_verified_at' => null,
    ]);

    $responses = collect([
        ['email' => 'not-found@example.test', 'password' => 'a long password with unicode é'],
        ['email' => $verified->email, 'password' => 'incorrect password'],
        ['email' => $disabled->email, 'password' => 'a long password with unicode é'],
        ['email' => $unverified->email, 'password' => 'a long password with unicode é'],
    ])->map(fn (array $credentials): TestResponse => $this->postJson('/v1/dashboard/auth/login', $credentials));

    $responses->each(function (TestResponse $response): void {
        $response->assertUnauthorized()
            ->assertExactJson([
                'error' => [
                    'type' => 'authentication_error',
                    'code' => 'authentication_required',
                    'message' => 'Authentication is required.',
                    'param' => null,
                ],
            ])
            ->assertHeader('X-Request-Id');
    });

    expect($responses->map(fn (TestResponse $response): int => $response->getStatusCode())->unique()->all())->toBe([401]);
});

it('limits login to five attempts per normalized email and ip', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/v1/dashboard/auth/login', [
            'email' => 'limited-login@example.test',
            'password' => 'incorrect password',
        ])->assertUnauthorized();
    }

    $response = $this->postJson('/v1/dashboard/auth/login', [
        'email' => ' LIMITED-LOGIN@example.test ',
        'password' => 'incorrect password',
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertTooManyRequests()->assertHeader('X-Request-Id')
        ->assertJsonPath('error.type', 'rate_limit_error')
        ->assertJsonPath('error.code', 'rate_limit_exceeded')
        ->assertJsonPath('error.param', null);
});

it('logs out by invalidating the session and regenerating the csrf token', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create([
        'name' => 'Owner',
        'email' => 'logout@example.test',
        'password' => 'a long password with unicode é',
        'email_verified_at' => now(),
    ]);
    $this->actingAs($user);
    $session = session();
    $session->put('_token', 'before-logout-token');

    $response = $this->postJson('/v1/dashboard/auth/logout');

    /** @var TestResponse<Response> $response */
    $response->assertOk()->assertExactJson(['authenticated' => false]);
    $this->assertGuest('web');
    expect($session->token())->not->toBe('before-logout-token');
    $response->assertHeader('X-Request-Id');
});

it('returns the same neutral forgot-password response for existing and unknown emails', function (): void {
    /** @var TestCase $this */
    Notification::fake();
    $email = 'forgot-'.Str::uuid().'@example.test';
    $user = User::factory()->create([
        'name' => 'Owner',
        'email' => $email,
        'password' => 'a long password with unicode é',
    ]);
    $disabled = User::factory()->create([
        'email' => 'disabled-forgot@example.test',
        'disabled_at' => now(),
    ]);

    $existing = $this->postJson('/v1/dashboard/auth/forgot-password', ['email' => $user->email]);
    $unknown = $this->postJson('/v1/dashboard/auth/forgot-password', [
        'email' => 'missing-'.Str::uuid().'@example.test',
    ]);
    $disabledResponse = $this->postJson('/v1/dashboard/auth/forgot-password', ['email' => $disabled->email]);

    /** @var TestResponse<Response> $existing */
    /** @var TestResponse<Response> $unknown */
    /** @var TestResponse<Response> $disabledResponse */
    $existing->assertOk();
    $unknown->assertOk()->assertExactJson($existing->json());
    $disabledResponse->assertOk()->assertExactJson($existing->json());
    Notification::assertNothingSent();
    expect(DB::table('email_outbox')->where('job_type', 'dashboard.password_reset_email')->count())->toBe(1)
        ->and(DB::table('email_outbox')->where('job_type', 'dashboard.password_reset_email')
            ->where('user_id', $disabled->id)->exists())->toBeFalse();
    $existing->assertHeader('X-Request-Id');
    $unknown->assertHeader('X-Request-Id');
});

it('stages password reset tokens encrypted and scrubs them after delivery', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    Bus::fake();
    Notification::fake();
    $user = User::factory()->create([
        'email' => 'reset-outbox@example.test',
        'disabled_at' => null,
    ]);

    $this->postJson('/v1/dashboard/auth/forgot-password', ['email' => $user->email])
        ->assertOk();

    $outbox = DB::table('email_outbox')
        ->where('job_type', 'dashboard.password_reset_email')
        ->where('user_id', $user->id)
        ->firstOrFail();
    $payload = json_decode((string) $outbox->payload, true, 512, JSON_THROW_ON_ERROR);
    $token = Crypt::decryptString($payload['encrypted_token']);

    expect($outbox->idempotency_key)
        ->toMatch('/^dashboard-password-reset:'.$user->id.':v1:[0-9a-f-]{36}$/')
        ->and(Password::broker()->tokenExists($user, $token))->toBeTrue();

    expect(Artisan::call('dashboard:drain-staged-jobs'))->toBe(0);
    Bus::assertDispatched(
        SendDashboardPasswordResetEmail::class,
        static fn (SendDashboardPasswordResetEmail $job): bool => $job->userId === $user->id
            && $job->idempotencyKey === $outbox->idempotency_key
            && $job->connection === 'redis',
    );

    $job = new SendDashboardPasswordResetEmail($user->id, $outbox->idempotency_key);
    $job->handle();
    $job->handle();

    Notification::assertSentTo(
        $user,
        ResetPassword::class,
        static function (ResetPassword $notification) use ($token, $user): bool {
            $mail = $notification->toMail($user);

            return $notification->token === $token
                && $mail instanceof MailMessage
                && is_string($mail->actionUrl)
                && str_starts_with(
                    $mail->actionUrl,
                    rtrim((string) config('app.dashboard_url'), '/').'/reset-password?',
                );
        },
    );
    $sentPayload = json_decode(
        (string) DB::table('email_outbox')->where('id', $outbox->id)->value('payload'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    expect($sentPayload)->not->toHaveKey('encrypted_token')
        ->and(DB::table('email_outbox')->where('id', $outbox->id)->value('sent_at'))->not->toBeNull()
        ->and(Notification::sent($user, ResetPassword::class))->toHaveCount(1);
});

it('skips password reset delivery when the account is disabled', function (): void {
    /** @var TestCase $this */
    Notification::fake();
    $user = User::factory()->create([
        'email' => 'disabled-reset-delivery@example.test',
        'disabled_at' => now(),
    ]);
    $outboxId = DB::table('email_outbox')->insertGetId([
        'idempotency_key' => 'dashboard-password-reset:'.$user->id.':v1',
        'job_type' => 'dashboard.password_reset_email',
        'user_id' => $user->id,
        'payload' => json_encode([
            'encrypted_token' => Crypt::encryptString('one-time-reset-token'),
        ], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'locked_until' => now()->addMinutes(5),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    (new SendDashboardPasswordResetEmail(
        $user->id,
        'dashboard-password-reset:'.$user->id.':v1',
    ))->handle();

    $outbox = DB::table('email_outbox')->where('id', $outboxId)->firstOrFail();
    $payload = json_decode((string) $outbox->payload, true, 512, JSON_THROW_ON_ERROR);
    Notification::assertNothingSent();
    expect($outbox->failed_at)->not->toBeNull()
        ->and($payload)->not->toHaveKey('encrypted_token');
});

it('scrubs password reset tokens after terminal delivery failure', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create(['email' => 'reset-failed@example.test']);
    $outboxId = DB::table('email_outbox')->insertGetId([
        'idempotency_key' => 'dashboard-password-reset:'.$user->id.':v1',
        'job_type' => 'dashboard.password_reset_email',
        'user_id' => $user->id,
        'payload' => json_encode([
            'encrypted_token' => Crypt::encryptString('one-time-reset-token'),
        ], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'locked_until' => now()->addMinutes(5),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    (new SendDashboardPasswordResetEmail(
        $user->id,
        'dashboard-password-reset:'.$user->id.':v1',
    ))->failed(new RuntimeException(str_repeat('x', 1100)));

    $outbox = DB::table('email_outbox')->where('id', $outboxId)->firstOrFail();
    $payload = json_decode((string) $outbox->payload, true, 512, JSON_THROW_ON_ERROR);
    expect($payload)->not->toHaveKey('encrypted_token')
        ->and(mb_strlen((string) $outbox->last_error))->toBe(1000)
        ->and($outbox->locked_until)->toBeNull()
        ->and($outbox->failed_at)->not->toBeNull();
});

it('does not overwrite a previously terminal password reset failure', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create(['email' => 'reset-already-failed@example.test']);
    $failedAt = now()->subMinute();
    $lastError = 'Earlier terminal delivery failure.';
    $key = 'dashboard-password-reset:'.$user->id.':v1:'.Str::uuid();
    $outboxId = DB::table('email_outbox')->insertGetId([
        'idempotency_key' => $key,
        'job_type' => 'dashboard.password_reset_email',
        'user_id' => $user->id,
        'payload' => json_encode(['user_id' => $user->id], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'failed_at' => $failedAt,
        'last_error' => $lastError,
        'created_at' => now()->subMinutes(2),
        'updated_at' => now()->subMinute(),
    ]);

    (new SendDashboardPasswordResetEmail($user->id, $key))
        ->failed(new RuntimeException('A later duplicate failure.'));

    $outbox = DB::table('email_outbox')->where('id', $outboxId)->firstOrFail();
    expect($outbox->failed_at)->toBe($failedAt->toDateTimeString())
        ->and($outbox->last_error)->toBe($lastError);
});

it('blocks password reset resend while delivery is pending', function (): void {
    /** @var TestCase $this */
    Carbon::setTestNow('2026-02-01 12:00:00 UTC');
    $user = User::factory()->create(['email' => 'reset-cooldown@example.test']);

    try {
        $this->postJson('/v1/dashboard/auth/forgot-password', ['email' => $user->email])->assertOk();
        $this->postJson('/v1/dashboard/auth/forgot-password', ['email' => $user->email])->assertOk();

        expect(DB::table('email_outbox')
            ->where('job_type', 'dashboard.password_reset_email')
            ->where('user_id', $user->id)
            ->count())->toBe(1);
    } finally {
        Carbon::setTestNow();
    }
});

it('enforces the 60-second password reset cooldown', function (): void {
    /** @var TestCase $this */
    Carbon::setTestNow('2026-02-01 12:00:00 UTC');
    $user = User::factory()->create(['email' => 'reset-cooldown-expiry@example.test']);

    try {
        $this->postJson('/v1/dashboard/auth/forgot-password', ['email' => $user->email])->assertOk();
        DB::table('email_outbox')
            ->where('job_type', 'dashboard.password_reset_email')
            ->where('user_id', $user->id)
            ->update(['sent_at' => now()]);

        Carbon::setTestNow(now()->addSeconds(59));
        $this->postJson('/v1/dashboard/auth/forgot-password', ['email' => $user->email])->assertOk();

        expect(DB::table('email_outbox')
            ->where('job_type', 'dashboard.password_reset_email')
            ->where('user_id', $user->id)
            ->count())->toBe(1);

        Carbon::setTestNow(now()->addSecond());
        $this->postJson('/v1/dashboard/auth/forgot-password', ['email' => $user->email])->assertOk();

        expect(DB::table('email_outbox')
            ->where('job_type', 'dashboard.password_reset_email')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->value('idempotency_key'))
            ->toMatch('/^dashboard-password-reset:'.$user->id.':v2:[0-9a-f-]{36}$/');
    } finally {
        Carbon::setTestNow();
    }
});

it('does not reuse password reset keys after outbox pruning', function (): void {
    /** @var TestCase $this */
    Carbon::setTestNow('2026-02-01 12:00:00 UTC');
    Notification::fake();
    $user = User::factory()->create(['email' => 'reset-key-pruning@example.test']);
    $legacyKey = 'dashboard-password-reset:'.$user->id.':v7';
    DB::table('email_outbox')->insert([
        'idempotency_key' => $legacyKey,
        'job_type' => 'dashboard.password_reset_email',
        'user_id' => $user->id,
        'payload' => json_encode(['encrypted_token' => 'legacy'], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'sent_at' => now()->subSeconds(61),
        'created_at' => now()->subSeconds(61),
        'updated_at' => now()->subSeconds(61),
    ]);

    try {
        $this->postJson('/v1/dashboard/auth/forgot-password', ['email' => $user->email])->assertOk();
        $firstOutbox = DB::table('email_outbox')
            ->where('job_type', 'dashboard.password_reset_email')
            ->where('user_id', $user->id)
            ->where('idempotency_key', '!=', $legacyKey)
            ->firstOrFail();
        $firstKey = (string) $firstOutbox->idempotency_key;
        expect($firstKey)->toMatch('/^dashboard-password-reset:'.$user->id.':v8:[0-9a-f-]{36}$/');

        DB::table('email_outbox')->where('id', $firstOutbox->id)->update([
            'sent_at' => now(),
            'created_at' => now(),
        ]);
        Carbon::setTestNow(now()->addSeconds(61));
        DB::table('email_outbox')->where('id', $firstOutbox->id)->delete();

        $this->postJson('/v1/dashboard/auth/forgot-password', ['email' => $user->email])->assertOk();
        $newOutbox = DB::table('email_outbox')
            ->where('job_type', 'dashboard.password_reset_email')
            ->where('user_id', $user->id)
            ->where('idempotency_key', '!=', $legacyKey)
            ->firstOrFail();
        $newKey = (string) $newOutbox->idempotency_key;

        (new SendDashboardPasswordResetEmail($user->id, $firstKey))->handle();

        expect($newKey)->toMatch('/^dashboard-password-reset:'.$user->id.':v8:[0-9a-f-]{36}$/')
            ->and($newKey)->not->toBe($firstKey)
            ->and(DB::table('email_outbox')->where('id', $newOutbox->id)->value('sent_at'))->toBeNull();
        Notification::assertNothingSent();
    } finally {
        Carbon::setTestNow();
    }
});

it('limits forgot-password requests to three per email', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    Notification::fake();
    $email = 'forgot-limited-'.Str::uuid().'@example.test';
    $user = User::factory()->create([
        'name' => 'Owner',
        'email' => $email,
        'password' => 'a long password with unicode é',
    ]);

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $this->postJson('/v1/dashboard/auth/forgot-password', ['email' => $user->email])->assertOk();
    }

    $response = $this->postJson('/v1/dashboard/auth/forgot-password', ['email' => $user->email]);

    /** @var TestResponse<Response> $response */
    $response->assertTooManyRequests()
        ->assertJsonPath('error.type', 'rate_limit_error')
        ->assertHeader('X-Request-Id');
});

it('limits forgot-password requests to five per ip across different emails', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    $this->withServerVariables([
        'REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254)),
    ]);

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/v1/dashboard/auth/forgot-password', [
            'email' => "forgot-ip-{$attempt}-".Str::uuid().'@example.test',
        ])->assertOk();
    }

    $response = $this->postJson('/v1/dashboard/auth/forgot-password', [
        'email' => 'forgot-ip-6-'.Str::uuid().'@example.test',
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertTooManyRequests()
        ->assertJsonPath('error.code', 'rate_limit_exceeded')
        ->assertHeader('X-Request-Id');
});

it('schedules dashboard staged-job draining every minute', function (): void {
    /** @var TestCase $this */
    expect(Artisan::call('schedule:list'))->toBe(0)
        ->and(Artisan::output())->toContain('dashboard:drain-staged-jobs');
});

it('keeps forgot-password usable when login attempts are rate limited', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    $email = 'independent-reset-'.Str::uuid().'@example.test';

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/v1/dashboard/auth/login', [
            'email' => $email,
            'password' => 'incorrect password',
        ])->assertUnauthorized();
    }

    $this->postJson('/v1/dashboard/auth/login', [
        'email' => $email,
        'password' => 'incorrect password',
    ])->assertTooManyRequests();

    $response = $this->postJson('/v1/dashboard/auth/forgot-password', [
        'email' => $email,
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertOk()
        ->assertExactJson(['message' => 'If the account exists, password reset instructions will be sent.']);
});

it('resets the password once and revokes all database-backed sessions', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create([
        'name' => 'Owner',
        'email' => 'reset@example.test',
        'password' => 'an old long password',
    ]);
    $token = Password::createToken($user);
    $sessionIds = [Str::random(40), Str::random(40)];

    foreach ($sessionIds as $sessionId) {
        DB::table('sessions')->insert([
            'id' => $sessionId,
            'user_id' => $user->id,
            'ip_address' => '192.0.2.1',
            'user_agent' => 'test',
            'payload' => '',
            'last_activity' => now()->timestamp,
        ]);
    }

    $payload = [
        'email' => $user->email,
        'token' => $token,
        'password' => 'a new long password with é',
    ];

    $response = $this->postJson('/v1/dashboard/auth/reset-password', $payload);

    /** @var TestResponse<Response> $response */
    $response->assertOk()
        ->assertExactJson(['message' => 'Your password has been reset.']);
    $user->refresh();

    expect(Hash::check($payload['password'], $user->getAuthPassword()))->toBeTrue()
        ->and(DB::table('sessions')->whereIn('id', $sessionIds)->count())->toBe(0);

    $reused = $this->postJson('/v1/dashboard/auth/reset-password', $payload);

    /** @var TestResponse<Response> $reused */
    $reused->assertUnprocessable()
        ->assertJsonPath('error.type', 'invalid_request_error')
        ->assertHeader('X-Request-Id');
});

it('rejects expired password reset tokens', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create(['email' => 'expired-reset@example.test']);
    $token = Password::createToken($user);
    Carbon::setTestNow(now()->addMinutes(61));

    try {
        $response = $this->postJson('/v1/dashboard/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'a new long password with é',
        ]);
    } finally {
        Carbon::setTestNow();
    }

    /** @var TestResponse<Response> $response */
    $response->assertUnprocessable()
        ->assertJsonPath('error.param', 'token')
        ->assertHeader('X-Request-Id');
});

it('verifies an account from a 60-minute signed link without a session and tolerates a repeated verification', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create([
        'name' => 'Owner',
        'email' => 'verify@example.test',
        'password' => 'a long password with unicode é',
    ]);
    $verificationUrl = URL::temporarySignedRoute(
        'dashboard.auth.verify',
        now()->addMinutes(60),
        ['id' => $user->public_id, 'hash' => sha1($user->email)],
    );

    $first = $this->getJson($verificationUrl);
    $second = $this->getJson($verificationUrl);

    /** @var TestResponse<Response> $first */
    /** @var TestResponse<Response> $second */
    $first->assertOk()->assertExactJson(['message' => 'Email address verified.']);
    $second->assertOk()->assertExactJson(['message' => 'Email address verified.']);
    $user->refresh();

    expect($user->email_verified_at)->not->toBeNull();
    $first->assertHeader('X-Request-Id');
});

it('rejects an expired signed verification link with the D-012 error envelope', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create([
        'email' => 'expired-verification@example.test',
        'email_verified_at' => null,
    ]);
    $expiredUrl = URL::temporarySignedRoute(
        'dashboard.auth.verify',
        now()->subMinute(),
        ['id' => $user->public_id, 'hash' => sha1($user->email)],
    );

    $response = $this->getJson($expiredUrl);

    /** @var TestResponse<Response> $response */
    $response->assertForbidden()
        ->assertExactJson([
            'error' => [
                'type' => 'permission_error',
                'code' => 'permission_denied',
                'message' => 'You do not have permission to perform this action.',
                'param' => null,
            ],
        ])
        ->assertHeader('X-Request-Id');
});

it('rejects a verification link with an invalid email hash', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create([
        'email' => 'invalid-hash@example.test',
        'email_verified_at' => null,
    ]);
    $signedUrl = URL::temporarySignedRoute(
        'dashboard.auth.verify',
        now()->addMinutes(60),
        ['id' => $user->public_id, 'hash' => sha1('different@example.test')],
    );

    $response = $this->getJson($signedUrl);

    /** @var TestResponse<Response> $response */
    $response->assertForbidden()
        ->assertJsonPath('error.type', 'permission_error')
        ->assertJsonPath('error.code', 'permission_denied')
        ->assertHeader('X-Request-Id');

    $user->refresh();

    expect($user->email_verified_at)->toBeNull();
});

it('resends verification only for eligible accounts and is idempotent for verified accounts', function (): void {
    /** @var TestCase $this */
    Notification::fake();
    $unverified = User::factory()->create([
        'name' => 'Owner',
        'email' => 'resend@example.test',
        'password' => 'a long password with unicode é',
        'email_verified_at' => null,
    ]);
    $verified = User::factory()->create([
        'name' => 'Verified',
        'email' => 'already-verified@example.test',
        'password' => 'a long password with unicode é',
        'email_verified_at' => now(),
    ]);

    $resend = $this->postJson('/v1/dashboard/auth/email/verification-notification', ['email' => $unverified->email]);
    $alreadyVerified = $this->postJson('/v1/dashboard/auth/email/verification-notification', ['email' => $verified->email]);

    /** @var TestResponse<Response> $resend */
    /** @var TestResponse<Response> $alreadyVerified */
    $resend->assertOk()->assertExactJson(['message' => 'If the account requires verification, instructions will be sent.']);
    $alreadyVerified->assertOk()->assertExactJson($resend->json());
    Notification::assertNothingSent();
    Notification::assertNotSentTo($verified, DashboardVerifyEmail::class);
    expect(DB::table('email_outbox')
        ->where('job_type', 'dashboard.verify_email')
        ->where('user_id', $unverified->id)
        ->where('idempotency_key', 'like', 'dashboard-verification:'.$unverified->id.':v1:%')
        ->exists())->toBeTrue();
    $resend->assertHeader('X-Request-Id');
});

it('blocks verification resend while pending and applies the 60-second cooldown', function (): void {
    /** @var TestCase $this */
    Carbon::setTestNow('2026-02-01 12:00:00 UTC');
    $user = User::factory()->create([
        'email' => 'verification-cooldown@example.test',
        'email_verified_at' => null,
    ]);
    $path = '/v1/dashboard/auth/email/verification-notification';

    try {
        $this->postJson($path, ['email' => $user->email])->assertOk();
        $this->postJson($path, ['email' => $user->email])->assertOk();
        expect(DB::table('email_outbox')
            ->where('job_type', 'dashboard.verify_email')
            ->where('user_id', $user->id)
            ->count())->toBe(1);

        DB::table('email_outbox')
            ->where('job_type', 'dashboard.verify_email')
            ->where('user_id', $user->id)
            ->update(['sent_at' => now()]);
        Carbon::setTestNow(now()->addSeconds(61));
        $this->postJson($path, ['email' => $user->email])->assertOk();

        expect(DB::table('email_outbox')
            ->where('job_type', 'dashboard.verify_email')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->value('idempotency_key'))
            ->toMatch('/^dashboard-verification:'.$user->id.':v2:[0-9a-f-]{36}$/');
    } finally {
        Carbon::setTestNow();
    }
});

it('does not reuse verification resend keys after outbox pruning', function (): void {
    /** @var TestCase $this */
    Carbon::setTestNow('2026-02-01 12:00:00 UTC');
    Notification::fake();
    $user = User::factory()->create([
        'email' => 'verification-key-pruning@example.test',
        'email_verified_at' => null,
    ]);
    $legacyKey = 'dashboard-verification:'.$user->id.':v7';
    DB::table('email_outbox')->insert([
        'idempotency_key' => $legacyKey,
        'job_type' => 'dashboard.verify_email',
        'user_id' => $user->id,
        'payload' => json_encode(['user_public_id' => $user->public_id], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'sent_at' => now()->subSeconds(61),
        'created_at' => now()->subSeconds(61),
        'updated_at' => now()->subSeconds(61),
    ]);
    $path = '/v1/dashboard/auth/email/verification-notification';

    try {
        $this->postJson($path, ['email' => $user->email])->assertOk();
        $firstOutbox = DB::table('email_outbox')
            ->where('job_type', 'dashboard.verify_email')
            ->where('user_id', $user->id)
            ->where('idempotency_key', '!=', $legacyKey)
            ->firstOrFail();
        $firstKey = (string) $firstOutbox->idempotency_key;
        expect($firstKey)->toMatch('/^dashboard-verification:'.$user->id.':v8:[0-9a-f-]{36}$/');

        DB::table('email_outbox')->where('id', $firstOutbox->id)->update([
            'sent_at' => now(),
            'created_at' => now(),
        ]);
        Carbon::setTestNow(now()->addSeconds(61));
        DB::table('email_outbox')->where('id', $firstOutbox->id)->delete();

        $this->postJson($path, ['email' => $user->email])->assertOk();
        $newOutbox = DB::table('email_outbox')
            ->where('job_type', 'dashboard.verify_email')
            ->where('user_id', $user->id)
            ->where('idempotency_key', '!=', $legacyKey)
            ->firstOrFail();
        $newKey = (string) $newOutbox->idempotency_key;

        (new SendDashboardVerificationEmail(
            $user->id,
            $firstKey,
            ['user_public_id' => $user->public_id],
        ))->handle();

        expect($newKey)->toMatch('/^dashboard-verification:'.$user->id.':v8:[0-9a-f-]{36}$/')
            ->and($newKey)->not->toBe($firstKey)
            ->and(DB::table('email_outbox')->where('id', $newOutbox->id)->value('sent_at'))->toBeNull();
        Notification::assertNothingSent();
    } finally {
        Carbon::setTestNow();
    }
});

it('limits verification resend to three requests per account', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    Notification::fake();
    $user = User::factory()->create([
        'name' => 'Owner',
        'email' => 'resend-limited@example.test',
        'password' => 'a long password with unicode é',
        'email_verified_at' => null,
    ]);

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $this->postJson('/v1/dashboard/auth/email/verification-notification', ['email' => $user->email])->assertOk();
    }

    $response = $this->postJson('/v1/dashboard/auth/email/verification-notification', ['email' => $user->email]);

    /** @var TestResponse<Response> $response */
    $response->assertTooManyRequests()
        ->assertExactJson([
            'error' => [
                'type' => 'rate_limit_error',
                'code' => 'rate_limit_exceeded',
                'message' => 'Too many requests. Please try again later.',
                'param' => null,
            ],
        ])
        ->assertHeader('X-Request-Id');
});

it('limits verification resend to five requests per ip across different emails', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    $this->withServerVariables([
        'REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254)),
    ]);

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/v1/dashboard/auth/email/verification-notification', [
            'email' => "resend-ip-{$attempt}-".Str::uuid().'@example.test',
        ])->assertOk();
    }

    $response = $this->postJson('/v1/dashboard/auth/email/verification-notification', [
        'email' => 'resend-ip-6-'.Str::uuid().'@example.test',
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertTooManyRequests()
        ->assertJsonPath('error.code', 'rate_limit_exceeded')
        ->assertHeader('X-Request-Id');
});

it('rolls back signup records when staging the verification email fails', function (): void {
    /** @var TestCase $this */
    DB::statement('ALTER TABLE email_outbox ADD CONSTRAINT email_outbox_test_reject CHECK (false)');
    Notification::fake();
    $email = 'outbox-failure-'.Str::uuid().'@example.test';

    $response = $this->postJson('/v1/dashboard/auth/register', [
        'name' => 'Owner',
        'merchant_name' => 'Owner Ltd',
        'email' => $email,
        'password' => 'a long password with unicode é',
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertInternalServerError();

    expect(User::query()->where('email', $email)->exists())->toBeFalse()
        ->and(DB::table('merchants')->count())->toBe(0)
        ->and(DB::table('email_outbox')->count())->toBe(0);

    Notification::assertNothingSent();
});

it('dispatches pending verification outbox rows to redis before marking them dispatched', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    Bus::fake();
    $user = User::factory()->create([
        'name' => 'Owner',
        'email' => 'outbox-dispatch@example.test',
        'email_verified_at' => null,
    ]);
    $idempotencyKey = 'verify_email:'.$user->id;
    $payload = ['user_public_id' => $user->public_id];
    $outboxId = DB::table('email_outbox')->insertGetId([
        'idempotency_key' => $idempotencyKey,
        'job_type' => 'dashboard.verify_email',
        'user_id' => $user->id,
        'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'locked_until' => null,
        'dispatched_at' => null,
        'sent_at' => null,
        'failed_at' => null,
        'last_error' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(Artisan::call('dashboard:drain-staged-jobs'))->toBe(0);

    $outboxRow = DB::table('email_outbox')->where('id', $outboxId)->first();

    if ($outboxRow === null) {
        $this->fail('The staged verification email row was not retained.');
    }

    expect($outboxRow->dispatched_at)->not->toBeNull()
        ->and($outboxRow->locked_until)->toBeNull()
        ->and($outboxRow->attempts)->toBe(0);

    Bus::assertDispatched(
        SendDashboardVerificationEmail::class,
        fn (SendDashboardVerificationEmail $job): bool => $job->userId === $user->id
            && $job->idempotencyKey === $idempotencyKey
            && $job->payload === $payload
            && $job->connection === 'redis',
    );
});

it('records poison outbox rows and continues processing the batch', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    Bus::fake();
    $user = User::factory()->create();
    $poisonRows = [
        ['job_type' => 'dashboard.verify_email', 'payload' => json_encode('not-an-object', JSON_THROW_ON_ERROR)],
        [
            'job_type' => 'dashboard.invitation_email',
            'payload' => json_encode(['invitation_id' => 'not-an-integer'], JSON_THROW_ON_ERROR),
        ],
        [
            'job_type' => 'dashboard.password_reset_email',
            'payload' => json_encode(['encrypted_token' => 12], JSON_THROW_ON_ERROR),
        ],
    ];
    $ids = [];

    foreach ($poisonRows as $index => $poisonRow) {
        $ids[] = DB::table('email_outbox')->insertGetId([
            'idempotency_key' => 'poison-'.$index.'-'.Str::uuid(),
            'job_type' => $poisonRow['job_type'],
            'user_id' => $user->id,
            'payload' => $poisonRow['payload'],
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    expect(Artisan::call('dashboard:drain-staged-jobs'))->toBe(1);

    foreach ($ids as $id) {
        $outbox = DB::table('email_outbox')->where('id', $id)->firstOrFail();
        expect($outbox->failed_at)->not->toBeNull()
            ->and($outbox->attempts)->toBe(0)
            ->and($outbox->locked_until)->toBeNull()
            ->and(mb_strlen((string) $outbox->last_error))->toBeLessThanOrEqual(1000);
    }

    Bus::assertNothingDispatched();
});

it('does not claim unknown dashboard job types during rolling deployment', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    Bus::fake();
    $user = User::factory()->create();
    $outboxId = DB::table('email_outbox')->insertGetId([
        'idempotency_key' => 'dashboard.future_email:'.$user->id.':v1:'.Str::uuid(),
        'job_type' => 'dashboard.future_email',
        'user_id' => $user->id,
        'payload' => json_encode(['future_payload' => true], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(Artisan::call('dashboard:drain-staged-jobs'))->toBe(0);

    $outbox = DB::table('email_outbox')->where('id', $outboxId)->firstOrFail();
    expect($outbox->dispatched_at)->toBeNull()
        ->and($outbox->failed_at)->toBeNull()
        ->and($outbox->locked_until)->toBeNull();
    Bus::assertNothingDispatched();
});
it('does not claim outbox rows at the queue push attempt ceiling', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    Bus::fake();
    $user = User::factory()->create(['email_verified_at' => null]);
    $payload = json_encode(['user_public_id' => $user->public_id], JSON_THROW_ON_ERROR);

    foreach ([['ceiling', 5], ['available', 4]] as [$suffix, $attempts]) {
        DB::table('email_outbox')->insert([
            'idempotency_key' => 'attempt-'.$suffix.'-'.$user->id,
            'job_type' => 'dashboard.verify_email',
            'user_id' => $user->id,
            'payload' => $payload,
            'attempts' => $attempts,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    expect(Artisan::call('dashboard:drain-staged-jobs'))->toBe(0);
    Bus::assertDispatchedTimes(SendDashboardVerificationEmail::class, 1);
    expect(DB::table('email_outbox')
        ->where('idempotency_key', 'attempt-ceiling-'.$user->id)
        ->value('dispatched_at'))->toBeNull();
});

it('does not dispatch an outbox row again after the first successful push', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    Bus::fake();
    $user = User::factory()->create([
        'name' => 'Owner',
        'email' => 'outbox-repeat@example.test',
        'email_verified_at' => null,
    ]);
    DB::table('email_outbox')->insert([
        'idempotency_key' => 'verify_email:'.$user->id,
        'job_type' => 'dashboard.verify_email',
        'user_id' => $user->id,
        'payload' => json_encode(['user_public_id' => $user->public_id], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(Artisan::call('dashboard:drain-staged-jobs'))->toBe(0)
        ->and(Artisan::call('dashboard:drain-staged-jobs'))->toBe(0);

    Bus::assertDispatchedTimes(SendDashboardVerificationEmail::class, 1);
});

it('does not claim a row locked by another drainer and recovers it after release', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    Bus::fake();
    $defaultConnection = (string) config('database.default');
    $connection = config('database.connections.'.config('database.default'));
    config([
        'database.connections.outbox_lock_holder' => $connection,
        'database.connections.outbox_lock_drainer' => $connection,
    ]);
    DB::purge('outbox_lock_holder');
    DB::purge('outbox_lock_drainer');

    $holder = DB::connection('outbox_lock_holder');
    $userIds = [];
    $outboxIds = [];
    $now = now();

    try {
        foreach (['locked', 'available'] as $suffix) {
            $userIds[] = $holder->table('users')->insertGetId([
                'public_id' => 'usr_'.Str::random(32),
                'name' => 'Owner',
                'email' => "outbox-{$suffix}-".Str::uuid().'@example.test',
                'password' => Hash::make('a long password'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach ($userIds as $userId) {
            $outboxIds[] = $holder->table('email_outbox')->insertGetId([
                'idempotency_key' => 'verify_email:'.$userId,
                'job_type' => 'dashboard.verify_email',
                'user_id' => $userId,
                'payload' => json_encode(['user_public_id' => 'usr_'.Str::random(32)], JSON_THROW_ON_ERROR),
                'attempts' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $holder->beginTransaction();
        $holder->table('email_outbox')->where('id', $outboxIds[0])->lockForUpdate()->first();
        config(['database.default' => 'outbox_lock_drainer']);

        expect(Artisan::call('dashboard:drain-staged-jobs'))->toBe(0);

        expect($holder->table('email_outbox')->where('id', $outboxIds[0])->value('dispatched_at'))->toBeNull()
            ->and($holder->table('email_outbox')->where('id', $outboxIds[1])->value('dispatched_at'))->not->toBeNull();

        $holder->commit();
        expect(Artisan::call('dashboard:drain-staged-jobs'))->toBe(0);

        expect($holder->table('email_outbox')->where('id', $outboxIds[0])->value('dispatched_at'))->not->toBeNull();
    } finally {
        if ($holder->transactionLevel() > 0) {
            $holder->rollBack();
        }

        config(['database.default' => $defaultConnection]);
        DB::purge('outbox_lock_drainer');
        $holder->table('email_outbox')->whereIn('id', $outboxIds)->delete();
        $holder->table('users')->whereIn('id', $userIds)->delete();
        DB::purge('outbox_lock_holder');
    }

    Bus::assertDispatchedTimes(SendDashboardVerificationEmail::class, 2);
});

it('increments outbox attempts on queue push failures and marks the fifth failure terminal', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    $user = User::factory()->create([
        'name' => 'Owner',
        'email' => 'outbox-push-failure@example.test',
        'email_verified_at' => null,
    ]);
    $outboxId = DB::table('email_outbox')->insertGetId([
        'idempotency_key' => 'verify_email:'.$user->id,
        'job_type' => 'dashboard.verify_email',
        'user_id' => $user->id,
        'payload' => json_encode(['user_public_id' => $user->public_id], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Queue::extend('dashboard-test-failing', static function (): ConnectorInterface {
        return new class implements ConnectorInterface
        {
            /**
             * @param  array<string, mixed>  $config
             */
            public function connect(array $config): SyncQueue
            {
                return new class extends SyncQueue
                {
                    public function push($job, $data = '', $queue = null)
                    {
                        throw new RuntimeException('Redis queue unavailable '.str_repeat('x', 1100));
                    }
                };
            }
        };
    });
    config(['queue.connections.redis.driver' => 'dashboard-test-failing']);

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        expect(Artisan::call('dashboard:drain-staged-jobs'))->toBe(1);
        $outboxRow = DB::table('email_outbox')->where('id', $outboxId)->first();

        if ($outboxRow === null) {
            $this->fail('The staged verification email row was not retained.');
        }

        expect($outboxRow->attempts)->toBe($attempt)
            ->and($outboxRow->locked_until)->toBeNull()
            ->and($outboxRow->dispatched_at)->toBeNull()
            ->and($outboxRow->last_error)->toContain('Redis queue unavailable')
            ->and(mb_strlen((string) $outboxRow->last_error))->toBe(1000);

        if ($attempt < 5) {
            expect($outboxRow->failed_at)->toBeNull();
        } else {
            expect($outboxRow->failed_at)->not->toBeNull();
        }
    }
});

it('reclaims an expired outbox lease', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    Bus::fake();
    $user = User::factory()->create([
        'name' => 'Owner',
        'email' => 'outbox-expired-lease@example.test',
        'email_verified_at' => null,
    ]);
    $outboxId = DB::table('email_outbox')->insertGetId([
        'idempotency_key' => 'verify_email:'.$user->id,
        'job_type' => 'dashboard.verify_email',
        'user_id' => $user->id,
        'payload' => json_encode(['user_public_id' => $user->public_id], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'locked_until' => now()->subMinute(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(Artisan::call('dashboard:drain-staged-jobs'))->toBe(0);

    $outboxRow = DB::table('email_outbox')->where('id', $outboxId)->first();

    if ($outboxRow === null) {
        $this->fail('The staged verification email row was not retained.');
    }

    expect($outboxRow->dispatched_at)->not->toBeNull();
    Bus::assertDispatched(SendDashboardVerificationEmail::class);
});

it('sends an eligible verification email once and marks the outbox row sent', function (): void {
    /** @var TestCase $this */
    Notification::fake();
    $user = User::factory()->create([
        'name' => 'Owner',
        'email' => 'outbox-send@example.test',
        'email_verified_at' => null,
        'disabled_at' => null,
    ]);
    $idempotencyKey = 'verify_email:'.$user->id;
    DB::table('email_outbox')->insert([
        'idempotency_key' => $idempotencyKey,
        'job_type' => 'dashboard.verify_email',
        'user_id' => $user->id,
        'payload' => json_encode(['user_public_id' => $user->public_id], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'dispatched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $job = new SendDashboardVerificationEmail($user->id, $idempotencyKey, [
        'user_public_id' => $user->public_id,
    ]);
    $job->handle();
    $job->handle();

    Notification::assertSentTo($user, DashboardVerifyEmail::class);
    expect(DB::table('email_outbox')->where('idempotency_key', $idempotencyKey)->value('sent_at'))
        ->not->toBeNull()
        ->and(Notification::sent($user, DashboardVerifyEmail::class))->toHaveCount(1);
});

it('skips verification jobs for missing, disabled, or already-verified users', function (): void {
    /** @var TestCase $this */
    Notification::fake();
    $disabled = User::factory()->create([
        'email' => 'outbox-disabled@example.test',
        'disabled_at' => now(),
        'email_verified_at' => null,
    ]);
    $verified = User::factory()->create([
        'email' => 'outbox-verified@example.test',
        'disabled_at' => null,
        'email_verified_at' => now(),
    ]);
    /** @var list<array{0: User, 1: string}> $userCases */
    $userCases = [
        [$disabled, 'verify_email:'.$disabled->id],
        [$verified, 'verify_email:'.$verified->id],
    ];

    foreach ($userCases as [$user, $idempotencyKey]) {
        DB::table('email_outbox')->insert([
            'idempotency_key' => $idempotencyKey,
            'job_type' => 'dashboard.verify_email',
            'user_id' => $user->id,
            'payload' => json_encode(['user_public_id' => $user->public_id], JSON_THROW_ON_ERROR),
            'attempts' => 0,
            'dispatched_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new SendDashboardVerificationEmail(
            $user->id,
            $idempotencyKey,
            ['user_public_id' => $user->public_id],
        ))->handle();
    }

    (new SendDashboardVerificationEmail(0, 'verify_email:missing-user', [
        'user_public_id' => 'usr_missing',
    ]))->handle();

    Notification::assertNothingSent();
    expect(DB::table('email_outbox')->where('idempotency_key', 'verify_email:'.$disabled->id)->value('sent_at'))
        ->toBeNull()
        ->and(DB::table('email_outbox')->where('idempotency_key', 'verify_email:'.$verified->id)->value('sent_at'))
        ->toBeNull();
});

it('marks exhausted verification emails failed and releases their leases', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create(['email_verified_at' => null]);
    $key = 'dashboard-verification:'.$user->id.':v1:'.Str::uuid();
    $outboxId = DB::table('email_outbox')->insertGetId([
        'idempotency_key' => $key,
        'job_type' => 'dashboard.verify_email',
        'user_id' => $user->id,
        'payload' => json_encode(['user_public_id' => $user->public_id], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'locked_until' => now()->addMinutes(5),
        'dispatched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    (new SendDashboardVerificationEmail($user->id, $key, [
        'user_public_id' => $user->public_id,
    ]))->failed(new RuntimeException(str_repeat('x', 1100)));

    $outbox = DB::table('email_outbox')->where('id', $outboxId)->firstOrFail();
    expect($outbox->failed_at)->not->toBeNull()
        ->and($outbox->locked_until)->toBeNull()
        ->and(mb_strlen((string) $outbox->last_error))->toBe(1000)
        ->and($outbox->sent_at)->toBeNull();
});

it('does not rewrite sent or already failed verification outbox rows', function (): void {
    /** @var TestCase $this */
    $sentUser = User::factory()->create(['email_verified_at' => null]);
    $failedUser = User::factory()->create(['email_verified_at' => null]);
    $sentKey = 'dashboard-verification:'.$sentUser->id.':v1:'.Str::uuid();
    $failedKey = 'dashboard-verification:'.$failedUser->id.':v1:'.Str::uuid();
    $sentAt = now()->subMinute();
    $failedAt = now()->subMinutes(2);
    $sentLease = now()->addMinutes(5);

    foreach ([
        [
            'idempotency_key' => $sentKey,
            'user_id' => $sentUser->id,
            'payload' => json_encode(['user_public_id' => $sentUser->public_id], JSON_THROW_ON_ERROR),
            'sent_at' => $sentAt,
            'failed_at' => null,
            'locked_until' => $sentLease,
            'last_error' => 'Keep sent row unchanged.',
        ],
        [
            'idempotency_key' => $failedKey,
            'user_id' => $failedUser->id,
            'payload' => json_encode(['user_public_id' => $failedUser->public_id], JSON_THROW_ON_ERROR),
            'sent_at' => null,
            'failed_at' => $failedAt,
            'locked_until' => null,
            'last_error' => 'Keep prior terminal error.',
        ],
    ] as $row) {
        DB::table('email_outbox')->insert([
            ...$row,
            'job_type' => 'dashboard.verify_email',
            'attempts' => 5,
            'created_at' => now()->subMinutes(3),
            'updated_at' => now(),
        ]);
    }

    (new SendDashboardVerificationEmail($sentUser->id, $sentKey, [
        'user_public_id' => $sentUser->public_id,
    ]))->failed(new RuntimeException('Late sent failure.'));
    (new SendDashboardVerificationEmail($failedUser->id, $failedKey, [
        'user_public_id' => $failedUser->public_id,
    ]))->failed(new RuntimeException('Duplicate terminal failure.'));

    expect(DB::table('email_outbox')->where('idempotency_key', $sentKey)->value('failed_at'))
        ->toBeNull()
        ->and(DB::table('email_outbox')->where('idempotency_key', $sentKey)->value('last_error'))
        ->toBe('Keep sent row unchanged.')
        ->and(DB::table('email_outbox')->where('idempotency_key', $sentKey)->value('locked_until'))
        ->toBe($sentLease->toDateTimeString())
        ->and(DB::table('email_outbox')->where('idempotency_key', $failedKey)->value('failed_at'))
        ->toBe($failedAt->toDateTimeString())
        ->and(DB::table('email_outbox')->where('idempotency_key', $failedKey)->value('last_error'))
        ->toBe('Keep prior terminal error.');
});

it('rate limits reset-password by normalized email and ip with the D-012 response headers', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    config(['cors.allowed_origins' => ['http://dashboard.example.test']]);

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $email = $attempt === 1
            ? 'Reset-Limited@example.test'
            : ' reset-limited@example.test ';
        $this->withHeader('Origin', 'http://dashboard.example.test')
            ->postJson('/v1/dashboard/auth/reset-password', [
                'email' => $email,
                'token' => 'invalid-token',
                'password' => 'a new long password with é',
            ])->assertUnprocessable();
    }

    $response = $this->withHeader('Origin', 'http://dashboard.example.test')
        ->postJson('/v1/dashboard/auth/reset-password', [
            'email' => 'RESET-LIMITED@example.test',
            'token' => 'invalid-token',
            'password' => 'a new long password with é',
        ]);

    /** @var TestResponse<Response> $response */
    $response->assertTooManyRequests()
        ->assertExactJson([
            'error' => [
                'type' => 'rate_limit_error',
                'code' => 'rate_limit_exceeded',
                'message' => 'Too many requests. Please try again later.',
                'param' => null,
            ],
        ])
        ->assertHeader('X-Request-Id')
        ->assertHeader('Access-Control-Expose-Headers', 'X-Request-Id');
});
