<?php

declare(strict_types=1);

use App\Enums\MerchantRole;
use App\Jobs\Dashboard\SendDashboardInvitationEmail;
use App\Mail\MerchantInvitationMail;
use App\Models\Merchant;
use App\Models\MerchantInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FailOnceInvitationTransport;
use Tests\TestCase;

uses(RefreshDatabase::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

function merchantForInvitations(User $owner): Merchant
{
    $merchant = Merchant::factory()->create();
    $merchant->users()->attach($owner->getKey(), ['role' => MerchantRole::Owner->value]);

    return $merchant;
}

function makeInvitationForDelivery(Merchant $merchant, User $inviter, string $email): MerchantInvitation
{
    return MerchantInvitation::query()->create([
        'public_id' => 'inv_'.Str::random(32),
        'merchant_id' => $merchant->getKey(),
        'email' => mb_strtolower(trim($email)),
        'role' => MerchantRole::Viewer->value,
        'token_hash' => null,
        'invited_by' => $inviter->getKey(),
        'expires_at' => now()->addDays(7),
        'accepted_at' => null,
    ]);
}

/**
 * @return object{
 *     id: int,
 *     idempotency_key: string,
 *     payload: string,
 *     user_id: int,
 *     sent_at: string|null
 * }
 */
function invitationOutboxRow(MerchantInvitation $invitation): object
{
    /** @var object{id: int, idempotency_key: string, payload: string, user_id: int, sent_at: string|null}|null $row */
    $row = DB::table('email_outbox')
        ->where('job_type', 'dashboard.invitation_email')
        ->where('payload->invitation_id', $invitation->getKey())
        ->latest('id')
        ->first(['id', 'idempotency_key', 'payload', 'user_id', 'sent_at']);

    if ($row === null) {
        throw new RuntimeException('The invitation outbox row was not staged.');
    }

    return $row;
}

function deliverInvitation(MerchantInvitation $invitation): string
{
    $row = invitationOutboxRow($invitation);
    (new SendDashboardInvitationEmail(
        (int) $invitation->getKey(),
        (string) $row->idempotency_key,
    ))->handle();

    $mail = Mail::sent(MerchantInvitationMail::class)->last();

    if (! $mail instanceof MerchantInvitationMail) {
        throw new RuntimeException('The invitation email was not sent.');
    }

    return $mail->token;
}

it('stages an invitation with an outbox payload containing only its internal id', function (): void {
    /** @var TestCase $this */
    Mail::fake();
    $owner = User::factory()->create();
    $merchant = merchantForInvitations($owner);

    $response = $this->actingAs($owner)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations',
        ['email' => ' New.Member@Example.Test ', 'role' => 'developer'],
    );

    /** @var TestResponse<Response> $response */
    $response->assertCreated()
        ->assertJsonPath('data.object', 'merchant_invitation')
        ->assertJsonPath('data.email', 'new.member@example.test')
        ->assertJsonPath('data.role', 'developer')
        ->assertJsonMissingPath('data.token')
        ->assertJsonMissingPath('data.token_hash');

    $invitation = MerchantInvitation::query()
        ->where('email', 'new.member@example.test')
        ->firstOrFail();
    $outbox = invitationOutboxRow($invitation);

    expect($invitation->token_hash)->toBeNull()
        ->and(json_decode((string) $outbox->payload, true, 512, JSON_THROW_ON_ERROR))
        ->toBe(['invitation_id' => $invitation->getKey()])
        ->and($outbox->user_id)->toBe($owner->getKey())
        ->and($outbox->sent_at)->toBeNull();

    Mail::assertNothingSent();
});

it('rejects duplicate pending invitations with the D-012 conflict envelope', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = merchantForInvitations($owner);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations';

    $this->actingAs($owner)->postJson($path, [
        'email' => 'duplicate@example.test',
        'role' => 'viewer',
    ])->assertCreated();

    $response = $this->actingAs($owner)->postJson($path, [
        'email' => ' DUPLICATE@example.test ',
        'role' => 'developer',
    ]);

    /** @var TestResponse<Response> $response */
    $response->assertConflict()
        ->assertExactJson([
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'invitation_already_pending',
                'message' => 'A pending invitation already exists for this email.',
                'param' => 'email',
            ],
        ]);

    expect(MerchantInvitation::query()->where('merchant_id', $merchant->getKey())->count())->toBe(1);
});

it('rejects invitations when the email already belongs to a merchant member', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $member = User::factory()->create(['email' => 'member@example.test']);
    $merchant = merchantForInvitations($owner);
    $merchant->users()->attach($member->getKey(), ['role' => MerchantRole::Developer->value]);

    $response = $this->actingAs($owner)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations',
        ['email' => 'MEMBER@example.test', 'role' => 'viewer'],
    );

    /** @var TestResponse<Response> $response */
    $response->assertConflict()->assertJsonPath('error.code', 'recipient_already_member');
    expect(MerchantInvitation::query()->count())->toBe(0);
});

it('allows authorized owners and admins to resend an invitation after delivery', function (): void {
    /** @var TestCase $this */
    Mail::fake();
    Carbon::setTestNow('2026-01-01 12:00:00 UTC');
    $owner = User::factory()->create();
    $merchant = merchantForInvitations($owner);
    $invitation = makeInvitationForDelivery($merchant, $owner, 'resend@example.test');
    $initialOutbox = DB::table('email_outbox')->insertGetId([
        'idempotency_key' => 'dashboard-invitation:'.$invitation->getKey().':initial',
        'job_type' => 'dashboard.invitation_email',
        'user_id' => $owner->getKey(),
        'payload' => json_encode(['invitation_id' => $invitation->getKey()], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'dispatched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $oldToken = Str::random(64);
    $invitation->forceFill(['token_hash' => hash('sha256', $oldToken)])->save();
    DB::table('email_outbox')->where('id', $initialOutbox)->update(['sent_at' => now()]);

    $this->actingAs($owner)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations/'.$invitation->public_id.'/resend',
    )->assertAccepted();

    $newOutbox = invitationOutboxRow($invitation);
    expect($newOutbox->id)->not->toBe($initialOutbox)
        ->and(json_decode((string) $newOutbox->payload, true, 512, JSON_THROW_ON_ERROR))
        ->toBe(['invitation_id' => $invitation->getKey()])
        ->and($invitation->refresh()->expires_at->toIso8601String())
        ->toBe(now()->addDays(7)->toIso8601String());
});

it('rejects resend while a previous invitation delivery is pending', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = merchantForInvitations($owner);
    $invitation = makeInvitationForDelivery($merchant, $owner, 'pending-delivery@example.test');
    DB::table('email_outbox')->insert([
        'idempotency_key' => 'dashboard-invitation:'.$invitation->getKey().':pending',
        'job_type' => 'dashboard.invitation_email',
        'user_id' => $owner->getKey(),
        'payload' => json_encode(['invitation_id' => $invitation->getKey()], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'dispatched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $response = $this->actingAs($owner)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations/'.$invitation->public_id.'/resend',
    );

    /** @var TestResponse<Response> $response */
    $response->assertConflict()->assertJsonPath('error.code', 'invitation_delivery_pending');
});

it('rejects resending an accepted invitation', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = merchantForInvitations($owner);
    $invitation = makeInvitationForDelivery($merchant, $owner, 'accepted-resend@example.test');
    $invitation->forceFill(['accepted_at' => now()])->save();

    $response = $this->actingAs($owner)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations/'.$invitation->public_id.'/resend',
    );

    /** @var TestResponse<Response> $response */
    $response->assertConflict()->assertJsonPath('error.code', 'invitation_already_accepted');
});

it('drains invitation outbox rows to the queue without exposing token data', function (): void {
    /** @var TestCase $this */
    config(['cache.default' => 'array']);
    Bus::fake();
    $owner = User::factory()->create();
    $merchant = merchantForInvitations($owner);
    $invitation = makeInvitationForDelivery($merchant, $owner, 'drain@example.test');
    $outbox = DB::table('email_outbox')->insertGetId([
        'idempotency_key' => 'dashboard-invitation:'.$invitation->getKey().':drain',
        'job_type' => 'dashboard.invitation_email',
        'user_id' => $owner->getKey(),
        'payload' => json_encode(['invitation_id' => $invitation->getKey()], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(Artisan::call('dashboard:drain-staged-jobs'))->toBe(0);

    Bus::assertDispatched(
        SendDashboardInvitationEmail::class,
        static fn (SendDashboardInvitationEmail $job): bool => $job->invitationId === $invitation->getKey(),
    );
    $row = DB::table('email_outbox')->where('id', $outbox)->firstOrFail();

    expect(json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR))
        ->toBe(['invitation_id' => $invitation->getKey()])
        ->and($invitation->refresh()->token_hash)->toBeNull();
});

it('sends an invitation using a one-time token and persists only its hash', function (): void {
    /** @var TestCase $this */
    Mail::fake();
    $owner = User::factory()->create();
    $merchant = merchantForInvitations($owner);
    $invitation = makeInvitationForDelivery($merchant, $owner, 'delivery@example.test');
    DB::table('email_outbox')->insert([
        'idempotency_key' => 'dashboard-invitation:'.$invitation->getKey().':delivery',
        'job_type' => 'dashboard.invitation_email',
        'user_id' => $owner->getKey(),
        'payload' => json_encode(['invitation_id' => $invitation->getKey()], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'dispatched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $token = deliverInvitation($invitation);

    Mail::assertSent(
        MerchantInvitationMail::class,
        static fn (MerchantInvitationMail $mail): bool => $mail->token === $token
            && $mail->hasTo('delivery@example.test'),
    );
    expect($token)->not->toBe('')
        ->and($invitation->refresh()->token_hash)->toBe(hash('sha256', $token))
        ->and((string) invitationOutboxRow($invitation)->payload)->not->toContain($token);
});

it('refuses to send invitation tokens through the log mailer outside tests', function (): void {
    $owner = User::factory()->create();
    $merchant = merchantForInvitations($owner);
    $invitation = makeInvitationForDelivery($merchant, $owner, 'safe-mailer@example.test');
    DB::table('email_outbox')->insert([
        'idempotency_key' => 'dashboard-invitation:'.$invitation->getKey().':log',
        'job_type' => 'dashboard.invitation_email',
        'user_id' => $owner->getKey(),
        'payload' => json_encode(['invitation_id' => $invitation->getKey()], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'dispatched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    config(['mail.default' => 'log']);
    app()->detectEnvironment(static fn (): string => 'production');

    expect(fn () => deliverInvitation($invitation))
        ->toThrow(LogicException::class);
    expect($invitation->refresh()->token_hash)->toBeNull();
});

it('mints a fresh token on a transient mail failure and invalidates the first token', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'retry@example.test']);
    $merchant = merchantForInvitations($owner);
    $invitation = makeInvitationForDelivery($merchant, $owner, $invitee->email);
    $outboxId = DB::table('email_outbox')->insertGetId([
        'idempotency_key' => 'dashboard-invitation:'.$invitation->getKey().':retry',
        'job_type' => 'dashboard.invitation_email',
        'user_id' => $owner->getKey(),
        'payload' => json_encode(['invitation_id' => $invitation->getKey()], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'dispatched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $transport = new FailOnceInvitationTransport;
    Mail::extend('invitation_fail_once', static fn (array $config): FailOnceInvitationTransport => $transport);
    config([
        'mail.default' => 'invitation_fail_once',
        'mail.mailers.invitation_fail_once' => ['transport' => 'invitation_fail_once'],
    ]);

    expect(fn () => (new SendDashboardInvitationEmail(
        (int) $invitation->getKey(),
        'dashboard-invitation:'.$invitation->getKey().':retry',
    ))->handle())->toThrow(RuntimeException::class);

    $firstHash = $invitation->refresh()->token_hash;
    (new SendDashboardInvitationEmail(
        (int) $invitation->getKey(),
        'dashboard-invitation:'.$invitation->getKey().':retry',
    ))->handle();
    $newHash = $invitation->refresh()->token_hash;
    preg_match('/"token":"([A-Za-z0-9]+)"/', $transport->messages[0], $firstMatch);
    preg_match('/"token":"([A-Za-z0-9]+)"/', $transport->messages[1], $secondMatch);

    if (! isset($firstMatch[1], $secondMatch[1])) {
        throw new RuntimeException('The test mail transport did not capture both tokens.');
    }

    expect($firstMatch[1])->toBeString()
        ->and($firstHash)->toBe(hash('sha256', $firstMatch[1]))
        ->and($newHash)->not->toBe($firstHash)
        ->and($secondMatch[1])->toBeString()
        ->and(hash('sha256', $secondMatch[1]))->toBe($newHash)
        ->and(DB::table('email_outbox')->where('id', $outboxId)->value('sent_at'))->not->toBeNull();
});

it('accepts an invitation for an existing user and adds exactly one merchant membership', function (): void {
    /** @var TestCase $this */
    Mail::fake();
    $owner = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'existing@example.test']);
    $merchant = merchantForInvitations($owner);
    $invitation = makeInvitationForDelivery($merchant, $owner, $invitee->email);
    DB::table('email_outbox')->insert([
        'idempotency_key' => 'dashboard-invitation:'.$invitation->getKey().':accept',
        'job_type' => 'dashboard.invitation_email',
        'user_id' => $owner->getKey(),
        'payload' => json_encode(['invitation_id' => $invitation->getKey()], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'dispatched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $token = deliverInvitation($invitation);

    $response = $this->actingAs($invitee)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations/'.$invitation->public_id.'/accept',
        ['token' => $token],
    );

    /** @var TestResponse<Response> $response */
    $response->assertOk()
        ->assertJsonPath('merchant_id', $merchant->public_id)
        ->assertJsonPath('role', 'viewer');

    expect($invitation->refresh()->accepted_at)->not->toBeNull()
        ->and($merchant->users()->whereKey($invitee->getKey())->count())->toBe(1);
    $this->assertSame(
        MerchantRole::Viewer->value,
        DB::table('merchant_user')
            ->where('merchant_id', $merchant->getKey())
            ->where('user_id', $invitee->getKey())
            ->value('role'),
    );
});

it('accepts an invitation for a newly registered user', function (): void {
    /** @var TestCase $this */
    Mail::fake();
    $owner = User::factory()->create();
    $merchant = merchantForInvitations($owner);
    $inviteeEmail = 'newly-registered@example.test';
    $invitation = makeInvitationForDelivery($merchant, $owner, $inviteeEmail);
    DB::table('email_outbox')->insert([
        'idempotency_key' => 'dashboard-invitation:'.$invitation->getKey().':new-user',
        'job_type' => 'dashboard.invitation_email',
        'user_id' => $owner->getKey(),
        'payload' => json_encode(['invitation_id' => $invitation->getKey()], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'dispatched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $token = deliverInvitation($invitation);

    $this->postJson('/v1/dashboard/auth/register', [
        'name' => 'New Member',
        'merchant_name' => 'New Member Ltd',
        'email' => $inviteeEmail,
        'password' => 'a long password with unicode é',
    ])->assertOk();
    $invitee = User::query()->where('email', $inviteeEmail)->firstOrFail();

    $response = $this->actingAs($invitee)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations/'.$invitation->public_id.'/accept',
        ['token' => $token],
    );

    /** @var TestResponse<Response> $response */
    $response->assertOk();
    expect($merchant->users()->whereKey($invitee->getKey())->count())->toBe(1);
});

it('rejects an invitation when the authenticated email does not match', function (): void {
    /** @var TestCase $this */
    Mail::fake();
    $owner = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'intended@example.test']);
    $otherUser = User::factory()->create(['email' => 'other@example.test']);
    $merchant = merchantForInvitations($owner);
    $invitation = makeInvitationForDelivery($merchant, $owner, $invitee->email);
    DB::table('email_outbox')->insert([
        'idempotency_key' => 'dashboard-invitation:'.$invitation->getKey().':wrong-email',
        'job_type' => 'dashboard.invitation_email',
        'user_id' => $owner->getKey(),
        'payload' => json_encode(['invitation_id' => $invitation->getKey()], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'dispatched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $token = deliverInvitation($invitation);

    $response = $this->actingAs($otherUser)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations/'.$invitation->public_id.'/accept',
        ['token' => $token],
    );

    /** @var TestResponse<Response> $response */
    $response->assertForbidden()
        ->assertJsonPath('error.code', 'permission_denied');
    expect($invitation->refresh()->accepted_at)->toBeNull()
        ->and($merchant->users()->whereKey($otherUser->getKey())->exists())->toBeFalse();
});

it('rejects an expired invitation', function (): void {
    /** @var TestCase $this */
    Mail::fake();
    $owner = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'expired@example.test']);
    $merchant = merchantForInvitations($owner);
    $invitation = makeInvitationForDelivery($merchant, $owner, $invitee->email);
    DB::table('email_outbox')->insert([
        'idempotency_key' => 'dashboard-invitation:'.$invitation->getKey().':expired',
        'job_type' => 'dashboard.invitation_email',
        'user_id' => $owner->getKey(),
        'payload' => json_encode(['invitation_id' => $invitation->getKey()], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'dispatched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $token = deliverInvitation($invitation);
    $invitation->forceFill(['expires_at' => now()->subSecond()])->save();

    $response = $this->actingAs($invitee)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations/'.$invitation->public_id.'/accept',
        ['token' => $token],
    );

    /** @var TestResponse<Response> $response */
    $response->assertConflict()->assertJsonPath('error.code', 'invitation_expired');
    expect($invitation->refresh()->accepted_at)->toBeNull();
});

it('rejects replaying an accepted invitation without duplicating membership', function (): void {
    /** @var TestCase $this */
    Mail::fake();
    $owner = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'replay@example.test']);
    $merchant = merchantForInvitations($owner);
    $invitation = makeInvitationForDelivery($merchant, $owner, $invitee->email);
    DB::table('email_outbox')->insert([
        'idempotency_key' => 'dashboard-invitation:'.$invitation->getKey().':replay',
        'job_type' => 'dashboard.invitation_email',
        'user_id' => $owner->getKey(),
        'payload' => json_encode(['invitation_id' => $invitation->getKey()], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'dispatched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $token = deliverInvitation($invitation);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations/'.$invitation->public_id.'/accept';

    $this->actingAs($invitee)->postJson($path, ['token' => $token])->assertOk();
    $replay = $this->actingAs($invitee)->postJson($path, ['token' => $token]);

    /** @var TestResponse<Response> $replay */
    $replay->assertConflict()
        ->assertJsonPath('error.type', 'invalid_request_error')
        ->assertJsonPath('error.code', 'invitation_already_accepted');
    expect($merchant->users()->whereKey($invitee->getKey())->count())->toBe(1);
});

it('rejects using an invitation id from another merchant', function (): void {
    /** @var TestCase $this */
    Mail::fake();
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'cross-merchant@example.test']);
    $merchantA = merchantForInvitations($ownerA);
    $merchantB = merchantForInvitations($ownerB);
    $invitation = makeInvitationForDelivery($merchantB, $ownerB, $invitee->email);
    DB::table('email_outbox')->insert([
        'idempotency_key' => 'dashboard-invitation:'.$invitation->getKey().':cross-merchant',
        'job_type' => 'dashboard.invitation_email',
        'user_id' => $ownerB->getKey(),
        'payload' => json_encode(['invitation_id' => $invitation->getKey()], JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'dispatched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $token = deliverInvitation($invitation);

    $response = $this->actingAs($invitee)->postJson(
        '/v1/dashboard/merchants/'.$merchantA->public_id.'/invitations/'.$invitation->public_id.'/accept',
        ['token' => $token],
    );

    /** @var TestResponse<Response> $response */
    $response->assertNotFound();
    expect($invitation->refresh()->accepted_at)->toBeNull();
});
