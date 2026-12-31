<?php

declare(strict_types=1);

use App\Enums\MerchantRole;
use App\Models\Merchant;
use App\Models\MerchantInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    Cache::store('array')->flush();
});

function dashboardRateLimitMerchant(User $user, MerchantRole $role): Merchant
{
    $merchant = Merchant::factory()->create();
    $merchant->users()->attach($user->getKey(), ['role' => $role->value]);

    return $merchant;
}

function dashboardRateLimitInvitation(Merchant $merchant, User $inviter, string $email): MerchantInvitation
{
    $token = Str::random(64);

    return MerchantInvitation::query()->create([
        'public_id' => 'inv_'.Str::random(32),
        'merchant_id' => $merchant->getKey(),
        'email' => $email,
        'role' => MerchantRole::Viewer->value,
        'token_hash' => hash('sha256', $token),
        'invited_by' => $inviter->getKey(),
        'expires_at' => now()->addDay(),
        'accepted_at' => null,
    ]);
}

/**
 * @param  TestResponse<Response>  $response
 */
function assertDashboardRateLimited(TestResponse $response): void
{
    $response->assertStatus(429)
        ->assertExactJson([
            'error' => [
                'type' => 'rate_limit_error',
                'code' => 'rate_limit_exceeded',
                'message' => 'Too many requests. Please try again later.',
                'param' => null,
            ],
        ])
        ->assertHeader('X-Request-Id')
        ->assertHeader('Retry-After');
}

it('limits invitation creation by user and merchant to ten per hour', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = dashboardRateLimitMerchant($owner, MerchantRole::Owner);
    $otherMerchant = dashboardRateLimitMerchant($owner, MerchantRole::Owner);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations';

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->actingAs($owner)->postJson($path, [
            'email' => 'create-'.$attempt.'@example.test',
            'role' => 'viewer',
        ])->assertCreated();
    }

    $limited = $this->actingAs($owner)->postJson($path, [
        'email' => 'create-over-limit@example.test',
        'role' => 'viewer',
    ]);

    /** @var TestResponse<Response> $limited */
    assertDashboardRateLimited($limited);

    $this->actingAs($owner)->postJson(
        '/v1/dashboard/merchants/'.$otherMerchant->public_id.'/invitations',
        ['email' => 'other-merchant@example.test', 'role' => 'viewer'],
    )->assertCreated();
});

it('limits invitation resend by user and invitation to three per fifteen minutes', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = dashboardRateLimitMerchant($owner, MerchantRole::Owner);
    $invitation = dashboardRateLimitInvitation($merchant, $owner, 'resend-limit@example.test');
    $otherInvitation = dashboardRateLimitInvitation($merchant, $owner, 'other-resend@example.test');
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations/';
    $invitationPath = $path.$invitation->public_id.'/resend';

    $this->actingAs($owner)->postJson($invitationPath)->assertAccepted();
    $this->actingAs($owner)->postJson($invitationPath)->assertConflict();
    $this->actingAs($owner)->postJson($invitationPath)->assertConflict();
    $limited = $this->actingAs($owner)->postJson($invitationPath);

    /** @var TestResponse<Response> $limited */
    assertDashboardRateLimited($limited);

    $this->actingAs($owner)->postJson($path.$otherInvitation->public_id.'/resend')->assertAccepted();
});

it('limits invitation acceptance by user and ip to ten per minute', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'accept-limit@example.test']);
    $otherInvitee = User::factory()->create(['email' => 'other-accept-limit@example.test']);
    $merchant = dashboardRateLimitMerchant($owner, MerchantRole::Owner);
    $invitation = dashboardRateLimitInvitation($merchant, $owner, $invitee->email);
    $otherInvitation = dashboardRateLimitInvitation($merchant, $owner, $otherInvitee->email);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations/';

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->actingAs($invitee)->postJson(
            $path.$invitation->public_id.'/accept',
            ['token' => 'incorrect-token'],
        )->assertNotFound();
    }

    $limited = $this->actingAs($invitee)->postJson(
        $path.$invitation->public_id.'/accept',
        ['token' => 'incorrect-token'],
    );

    /** @var TestResponse<Response> $limited */
    assertDashboardRateLimited($limited);

    $this->actingAs($otherInvitee)->postJson(
        $path.$otherInvitation->public_id.'/accept',
        ['token' => 'incorrect-token'],
    )->assertNotFound();
});

it('limits ownership transfers by user and merchant to five per hour', function (): void {
    /** @var TestCase $this */
    $admin = User::factory()->create();
    $target = User::factory()->create();
    $merchant = dashboardRateLimitMerchant($admin, MerchantRole::Admin);
    $merchant->users()->attach($target->getKey(), ['role' => MerchantRole::Viewer->value]);
    $otherMerchant = dashboardRateLimitMerchant($admin, MerchantRole::Admin);
    $otherMerchant->users()->attach($target->getKey(), ['role' => MerchantRole::Viewer->value]);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/ownership-transfers';

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->actingAs($admin)->postJson($path, ['user_id' => $target->public_id])->assertForbidden();
    }

    $limited = $this->actingAs($admin)->postJson($path, ['user_id' => $target->public_id]);

    /** @var TestResponse<Response> $limited */
    assertDashboardRateLimited($limited);

    $this->actingAs($admin)->postJson(
        '/v1/dashboard/merchants/'.$otherMerchant->public_id.'/ownership-transfers',
        ['user_id' => $target->public_id],
    )->assertForbidden();
});

it('limits team mutations by user and merchant to twenty per minute', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $merchant = dashboardRateLimitMerchant($owner, MerchantRole::Owner);
    $merchant->users()->attach($member->getKey(), ['role' => MerchantRole::Viewer->value]);
    $path = '/v1/dashboard/merchants/'.$merchant->public_id.'/team/'.$member->public_id;

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $this->actingAs($owner)->patchJson($path, ['role' => 'developer'])->assertNoContent();
    }

    $limited = $this->actingAs($owner)->patchJson($path, ['role' => 'developer']);

    /** @var TestResponse<Response> $limited */
    assertDashboardRateLimited($limited);
});

it('limits dashboard reads by user to sixty per minute across merchants', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $firstMerchant = dashboardRateLimitMerchant($owner, MerchantRole::Owner);
    $secondMerchant = dashboardRateLimitMerchant($owner, MerchantRole::Owner);
    $firstPath = '/v1/dashboard/merchants/'.$firstMerchant->public_id.'/team';
    $secondPath = '/v1/dashboard/merchants/'.$secondMerchant->public_id.'/team';

    for ($attempt = 0; $attempt < 30; $attempt++) {
        $this->actingAs($owner)->getJson($firstPath)->assertOk();
        $this->actingAs($owner)->getJson($secondPath)->assertOk();
    }

    $limited = $this->actingAs($owner)->getJson($firstPath);

    /** @var TestResponse<Response> $limited */
    assertDashboardRateLimited($limited);
});
