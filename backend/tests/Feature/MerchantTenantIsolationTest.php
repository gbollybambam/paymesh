<?php

declare(strict_types=1);

use App\Enums\MerchantRole;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

function merchantWithRole(User $user, MerchantRole $role): Merchant
{
    $merchant = Merchant::factory()->create();
    $merchant->users()->attach($user->getKey(), ['role' => $role->value]);

    return $merchant;
}

it('returns 404 when a merchant member requests another merchants team', function (): void {
    /** @var TestCase $this */
    $memberA = User::factory()->create();
    $memberB = User::factory()->create();
    $merchantA = merchantWithRole($memberA, MerchantRole::Owner);
    $merchantB = merchantWithRole($memberB, MerchantRole::Owner);

    $response = $this->actingAs($memberA)
        ->withHeader('Accept', 'application/json')
        ->getJson('/v1/dashboard/merchants/'.$merchantB->public_id.'/team');

    /** @var TestResponse<Response> $response */
    $response->assertNotFound()
        ->assertJson([
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'resource_missing',
                'message' => 'The requested resource was not found.',
                'param' => null,
            ],
        ])
        ->assertHeader('X-Request-Id')
        ->assertDontSee((string) $merchantB->getKey())
        ->assertDontSee($memberB->public_id);

    expect($merchantA->public_id)->not->toBe($merchantB->public_id);
});

it('returns the same 404 envelope for unknown and non-member merchant ids', function (): void {
    /** @var TestCase $this */
    $actor = User::factory()->create();
    $merchant = merchantWithRole(User::factory()->create(), MerchantRole::Owner);

    $knownResponse = $this->actingAs($actor)
        ->getJson('/v1/dashboard/merchants/'.$merchant->public_id.'/team');
    $unknownResponse = $this->actingAs($actor)
        ->getJson('/v1/dashboard/merchants/mer_does_not_exist/team');

    /** @var TestResponse<Response> $knownResponse */
    /** @var TestResponse<Response> $unknownResponse */
    $knownResponse->assertNotFound()->assertExactJson($unknownResponse->json());
    $unknownResponse->assertNotFound()
        ->assertJsonPath('error.code', 'resource_missing')
        ->assertHeader('X-Request-Id');
});

it('allows a member to access the active merchant selected by public id', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = merchantWithRole($owner, MerchantRole::Owner);

    $response = $this->actingAs($owner)
        ->getJson('/v1/dashboard/merchants/'.$merchant->public_id);

    /** @var TestResponse<Response> $response */
    $response->assertOk()
        ->assertJsonPath('data.id', $merchant->public_id)
        ->assertJsonPath('data.object', 'merchant')
        ->assertJsonPath('data.livemode', false)
        ->assertJsonMissingPath('data.user_id');
});

it('rejects unauthenticated access to merchant and team operations', function (): void {
    /** @var TestCase $this */
    $merchant = Merchant::factory()->create();
    $user = User::factory()->create();

    $responses = [
        $this->withHeader('Accept', 'application/json')->getJson('/v1/dashboard/merchants'),
        $this->withHeader('Accept', 'application/json')->getJson('/v1/dashboard/merchants/'.$merchant->public_id),
        $this->withHeader('Accept', 'application/json')->getJson('/v1/dashboard/merchants/'.$merchant->public_id.'/team'),
        $this->withHeader('Accept', 'application/json')->postJson('/v1/dashboard/merchants/'.$merchant->public_id.'/invitations', [
            'email' => 'new-member@example.test',
            'role' => 'viewer',
        ]),
        $this->withHeader('Accept', 'application/json')->deleteJson('/v1/dashboard/merchants/'.$merchant->public_id.'/team/me'),
        $this->withHeader('Accept', 'application/json')->postJson('/v1/dashboard/merchants/'.$merchant->public_id.'/ownership-transfers', [
            'user_id' => $user->public_id,
        ]),
        $this->withHeader('Accept', 'application/json')->postJson('/v1/dashboard/merchants/'.$merchant->public_id.'/invitations/ inv_example /resend'),
        $this->withHeader('Accept', 'application/json')->postJson('/v1/dashboard/merchants/'.$merchant->public_id.'/invitations/inv_example/accept', [
            'token' => 'not-a-real-token',
        ]),
    ];

    foreach ($responses as $response) {
        /** @var TestResponse<Response> $response */
        $response->assertUnauthorized()
            ->assertJsonPath('error.type', 'authentication_error')
            ->assertHeader('X-Request-Id');
    }
});

it('enforces the complete owner ability matrix', function (): void {
    $owner = User::factory()->create();
    $merchant = merchantWithRole($owner, MerchantRole::Owner);
    $target = User::factory()->create();
    $merchant->users()->attach($target->getKey(), ['role' => MerchantRole::Viewer->value]);
    $abilities = [
        'view' => true,
        'viewPayments' => true,
        'managePayments' => true,
        'viewLogs' => true,
        'manageApiKeys' => true,
        'manageWebhooks' => true,
        'manageSettings' => true,
        'viewTeam' => true,
        'inviteMembers' => true,
        'changeMemberRoles' => true,
        'removeMembers' => true,
    ];

    foreach ($abilities as $ability => $expected) {
        expect(Gate::forUser($owner)->allows($ability, $merchant))->toBe($expected);
    }

    expect(Gate::forUser($owner)->allows('transferOwnership', [$merchant, $target]))->toBeTrue();
});

it('enforces the complete admin ability matrix without owner operations', function (): void {
    $admin = User::factory()->create();
    $merchant = merchantWithRole($admin, MerchantRole::Admin);
    $target = User::factory()->create();
    $merchant->users()->attach($target->getKey(), ['role' => MerchantRole::Viewer->value]);
    $abilities = [
        'view' => true,
        'viewPayments' => true,
        'managePayments' => true,
        'viewLogs' => true,
        'manageApiKeys' => true,
        'manageWebhooks' => true,
        'manageSettings' => true,
        'viewTeam' => true,
        'inviteMembers' => true,
        'changeMemberRoles' => true,
        'removeMembers' => true,
    ];

    foreach ($abilities as $ability => $expected) {
        expect(Gate::forUser($admin)->allows($ability, $merchant))->toBe($expected);
    }

    expect(Gate::forUser($admin)->allows('transferOwnership', [$merchant, $target]))->toBeFalse();
});

it('enforces the complete developer ability matrix', function (): void {
    $developer = User::factory()->create();
    $merchant = merchantWithRole($developer, MerchantRole::Developer);
    $target = User::factory()->create();
    $merchant->users()->attach($target->getKey(), ['role' => MerchantRole::Viewer->value]);
    $abilities = [
        'view' => true,
        'viewPayments' => true,
        'managePayments' => false,
        'viewLogs' => true,
        'manageApiKeys' => true,
        'manageWebhooks' => true,
        'manageSettings' => false,
        'viewTeam' => false,
        'inviteMembers' => false,
        'changeMemberRoles' => false,
        'removeMembers' => false,
    ];

    foreach ($abilities as $ability => $expected) {
        expect(Gate::forUser($developer)->allows($ability, $merchant))->toBe($expected);
    }

    expect(Gate::forUser($developer)->allows('transferOwnership', [$merchant, $target]))->toBeFalse();
});

it('enforces the complete viewer ability matrix', function (): void {
    $viewer = User::factory()->create();
    $merchant = merchantWithRole($viewer, MerchantRole::Viewer);
    $target = User::factory()->create();
    $merchant->users()->attach($target->getKey(), ['role' => MerchantRole::Viewer->value]);
    $abilities = [
        'view' => true,
        'viewPayments' => true,
        'managePayments' => false,
        'viewLogs' => true,
        'manageApiKeys' => false,
        'manageWebhooks' => false,
        'manageSettings' => false,
        'viewTeam' => false,
        'inviteMembers' => false,
        'changeMemberRoles' => false,
        'removeMembers' => false,
    ];

    foreach ($abilities as $ability => $expected) {
        expect(Gate::forUser($viewer)->allows($ability, $merchant))->toBe($expected);
    }

    expect(Gate::forUser($viewer)->allows('transferOwnership', [$merchant, $target]))->toBeFalse();
});

it('denies merchant abilities to a non-member by default', function (): void {
    $user = User::factory()->create();
    $merchant = Merchant::factory()->create();

    expect(Gate::forUser($user)->allows('viewPayments', $merchant))->toBeFalse()
        ->and(Gate::forUser($user)->allows('manageApiKeys', $merchant))->toBeFalse()
        ->and(Gate::forUser($user)->allows('transferOwnership', [$merchant, $user]))->toBeFalse();
});

it('prevents an admin from changing an owners role', function (): void {
    /** @var TestCase $this */
    $admin = User::factory()->create();
    $owner = User::factory()->create();
    $merchant = merchantWithRole($owner, MerchantRole::Owner);
    $merchant->users()->attach($admin->getKey(), ['role' => MerchantRole::Admin->value]);

    $response = $this->actingAs($admin)->patchJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/team/'.$owner->public_id,
        ['role' => 'viewer'],
    );

    /** @var TestResponse<Response> $response */
    $response->assertForbidden()
        ->assertJsonPath('error.code', 'permission_denied');

    $this->assertSame(
        MerchantRole::Owner->value,
        DB::table('merchant_user')
            ->where('merchant_id', $merchant->getKey())
            ->where('user_id', $owner->getKey())
            ->value('role'),
    );
});

it('returns 403 for a same-merchant vertical privilege escalation', function (): void {
    /** @var TestCase $this */
    $viewer = User::factory()->create();
    $merchant = merchantWithRole($viewer, MerchantRole::Viewer);

    $response = $this->actingAs($viewer)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/invitations',
        ['email' => 'new-member@example.test', 'role' => 'viewer'],
    );

    /** @var TestResponse<Response> $response */
    $response->assertForbidden()
        ->assertJsonPath('error.type', 'permission_error')
        ->assertHeader('X-Request-Id');
});

it('prevents the last owner from leaving the merchant', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = merchantWithRole($owner, MerchantRole::Owner);

    $response = $this->actingAs($owner)
        ->deleteJson('/v1/dashboard/merchants/'.$merchant->public_id.'/team/me');

    /** @var TestResponse<Response> $response */
    $response->assertConflict()
        ->assertJsonPath('error.code', 'last_owner_required');

    expect($merchant->users()->whereKey($owner->getKey())->exists())->toBeTrue();
});

it('allows an owner to leave when another owner remains', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $remainingOwner = User::factory()->create();
    $merchant = merchantWithRole($owner, MerchantRole::Owner);
    $merchant->users()->attach($remainingOwner->getKey(), ['role' => MerchantRole::Owner->value]);

    $response = $this->actingAs($owner)
        ->deleteJson('/v1/dashboard/merchants/'.$merchant->public_id.'/team/me');

    /** @var TestResponse<Response> $response */
    $response->assertNoContent();
    expect($merchant->users()->whereKey($owner->getKey())->exists())->toBeFalse()
        ->and($merchant->users()->wherePivot('role', MerchantRole::Owner->value)->count())->toBe(1);
});

it('transfers ownership atomically and demotes the prior owner to admin', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $target = User::factory()->create();
    $merchant = merchantWithRole($owner, MerchantRole::Owner);
    $merchant->users()->attach($target->getKey(), ['role' => MerchantRole::Viewer->value]);

    $response = $this->actingAs($owner)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/ownership-transfers',
        ['user_id' => $target->public_id],
    );

    /** @var TestResponse<Response> $response */
    $response->assertOk()
        ->assertJsonPath('owner_id', $target->public_id)
        ->assertJsonStructure(['id', 'object', 'created', 'livemode', 'owner_id']);

    $this->assertSame(
        MerchantRole::Admin->value,
        DB::table('merchant_user')
            ->where('merchant_id', $merchant->getKey())
            ->where('user_id', $owner->getKey())
            ->value('role'),
    );
    $this->assertSame(
        MerchantRole::Owner->value,
        DB::table('merchant_user')
            ->where('merchant_id', $merchant->getKey())
            ->where('user_id', $target->getKey())
            ->value('role'),
    );
    expect($merchant->users()->wherePivot('role', MerchantRole::Owner->value)->count())->toBe(1);
});

it('returns forbidden when a demoted owner retries a transfer', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $target = User::factory()->create();
    $merchant = merchantWithRole($owner, MerchantRole::Owner);
    $merchant->users()->attach($target->getKey(), ['role' => MerchantRole::Viewer->value]);

    $this->actingAs($owner)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/ownership-transfers',
        ['user_id' => $target->public_id],
    )->assertOk();

    $retry = $this->actingAs($owner)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/ownership-transfers',
        ['user_id' => $target->public_id],
    );

    /** @var TestResponse<Response> $retry */
    $retry->assertForbidden()
        ->assertExactJson([
            'error' => [
                'type' => 'permission_error',
                'code' => 'permission_denied',
                'message' => 'You do not have permission to perform this action.',
                'param' => null,
            ],
        ]);
});

it('returns a conflict when an owner transfers ownership to themself', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = merchantWithRole($owner, MerchantRole::Owner);

    $response = $this->actingAs($owner)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/ownership-transfers',
        ['user_id' => $owner->public_id],
    );

    /** @var TestResponse<Response> $response */
    $response->assertConflict()
        ->assertJsonPath('error.code', 'ownership_transfer_conflict')
        ->assertHeader('X-Request-Id');
    expect($merchant->users()->wherePivot('role', MerchantRole::Owner->value)->count())->toBe(1);
});

it('returns a conflict when the ownership target already owns the merchant', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $target = User::factory()->create();
    $merchant = merchantWithRole($owner, MerchantRole::Owner);
    $merchant->users()->attach($target->getKey(), ['role' => MerchantRole::Owner->value]);

    $response = $this->actingAs($owner)->postJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/ownership-transfers',
        ['user_id' => $target->public_id],
    );

    /** @var TestResponse<Response> $response */
    $response->assertConflict()
        ->assertJsonPath('error.code', 'ownership_transfer_conflict')
        ->assertHeader('X-Request-Id');
    expect($merchant->users()->wherePivot('role', MerchantRole::Owner->value)->count())->toBe(2);
});

it('rejects whitespace-only merchant team cursors', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $merchant = merchantWithRole($owner, MerchantRole::Owner);

    $startingAfter = $this->actingAs($owner)->getJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/team?starting_after=%20%20%20',
    );
    $endingBefore = $this->actingAs($owner)->getJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/team?ending_before=%20%20%20',
    );
    $bothCursors = $this->actingAs($owner)->getJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/team?starting_after=cursor-a&ending_before=cursor-b',
    );

    /** @var TestResponse<Response> $startingAfter */
    /** @var TestResponse<Response> $endingBefore */
    /** @var TestResponse<Response> $bothCursors */
    $startingAfter->assertUnprocessable()->assertJsonPath('error.param', 'starting_after');
    $endingBefore->assertUnprocessable()->assertJsonPath('error.param', 'ending_before');
    $bothCursors->assertUnprocessable();
});

it('paginates merchant team users through qualified joined ids', function (): void {
    /** @var TestCase $this */
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $merchant = merchantWithRole($owner, MerchantRole::Owner);
    $merchant->users()->attach($member->getKey(), ['role' => MerchantRole::Viewer->value]);

    $firstPage = $this->actingAs($owner)->getJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/team?limit=1',
    );

    /** @var TestResponse<Response> $firstPage */
    $firstPage->assertOk()
        ->assertJsonPath('object', 'list')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('has_more', true);
    $firstId = $firstPage->json('data.0.id');

    if (! is_string($firstId)) {
        throw new RuntimeException('The first team page did not contain a public user id.');
    }

    $secondPage = $this->actingAs($owner)->getJson(
        '/v1/dashboard/merchants/'.$merchant->public_id.'/team?limit=1&starting_after='.rawurlencode($firstId),
    );

    /** @var TestResponse<Response> $secondPage */
    $secondPage->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('has_more', false);
    expect($secondPage->json('data.0.id'))->not->toBe($firstId);
});

it('logs access-control denials with structured request context', function (): void {
    /** @var TestCase $this */
    $denialContext = null;
    Log::listen(static function (MessageLogged $event) use (&$denialContext): void {
        if ($event->message === 'access_control.denied') {
            $denialContext = $event->context;
        }
    });
    $actor = User::factory()->create();
    $merchant = merchantWithRole(User::factory()->create(), MerchantRole::Owner);
    $limiterKey = 'dashboard-reads:'.$actor->getAuthIdentifier();
    RateLimiter::clear(md5('dashboard-reads'.$limiterKey));

    $response = $this->actingAs($actor)
        ->getJson('/v1/dashboard/merchants/'.$merchant->public_id.'/team');

    /** @var TestResponse<Response> $response */
    $response->assertNotFound();
    $requestId = $response->headers->get('X-Request-Id');

    if (! is_array($denialContext)) {
        throw new RuntimeException('The access-control denial was not logged.');
    }

    /** @var array<string, mixed> $context */
    $context = $denialContext;
    $this->assertSame($requestId, $context['request_id']);
    $this->assertSame($actor->getKey(), $context['actor_user_id']);
    $this->assertSame($merchant->public_id, $context['target_merchant_public_id']);
    $this->assertSame('dashboard.merchants.team.index', $context['action']);
    $this->assertIsString($context['timestamp_utc']);
    $this->assertStringEndsWith('Z', $context['timestamp_utc']);
});
