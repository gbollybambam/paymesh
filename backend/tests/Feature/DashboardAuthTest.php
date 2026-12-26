<?php

declare(strict_types=1);

use App\Auth\DashboardVerifyEmail;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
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
    config(['cors.allowed_origins' => ['http://dashboard.example.test']]);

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
});

it('registers a merchant and user together with public ids and sends verification', function (): void {
    /** @var TestCase $this */
    Notification::fake();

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

    expect($user->public_id)->toStartWith('usr_')
        ->and($user->email_verified_at)->toBeNull()
        ->and(DB::table('merchants')->where('user_id', $user->id)->count())->toBe(1)
        ->and(DB::table('merchants')->where('user_id', $user->id)->value('public_id'))->toStartWith('mrc_');

    Notification::assertSentTo($user, DashboardVerifyEmail::class);
    $verificationMail = (new DashboardVerifyEmail)->toMail($user);

    if (! $verificationMail instanceof MailMessage) {
        $this->fail('The verification notification did not return a mail message.');
    }

    expect($verificationMail->actionUrl)->toContain('/'.$user->public_id.'/'.sha1($user->email));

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
        ->and(DB::table('merchants')->count())->toBe(1);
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

    $existing = $this->postJson('/v1/dashboard/auth/forgot-password', ['email' => $user->email]);
    $unknown = $this->postJson('/v1/dashboard/auth/forgot-password', [
        'email' => 'missing-'.Str::uuid().'@example.test',
    ]);

    /** @var TestResponse<Response> $existing */
    /** @var TestResponse<Response> $unknown */
    $existing->assertOk();
    $unknown->assertOk()->assertExactJson($existing->json());
    Notification::assertSentTo($user, ResetPassword::class);
    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
        $mail = $notification->toMail($user);

        return $mail instanceof MailMessage
            && is_string($mail->actionUrl)
            && str_starts_with($mail->actionUrl, rtrim((string) config('app.dashboard_url'), '/').'/reset-password?');
    });
    $existing->assertHeader('X-Request-Id');
    $unknown->assertHeader('X-Request-Id');
});

it('limits forgot-password requests to three per email', function (): void {
    /** @var TestCase $this */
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

it('keeps forgot-password usable when login attempts are rate limited', function (): void {
    /** @var TestCase $this */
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
    Notification::assertSentTo($unverified, DashboardVerifyEmail::class);
    Notification::assertNotSentTo($verified, DashboardVerifyEmail::class);
    $resend->assertHeader('X-Request-Id');
});

it('limits verification resend to three requests per account', function (): void {
    /** @var TestCase $this */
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
