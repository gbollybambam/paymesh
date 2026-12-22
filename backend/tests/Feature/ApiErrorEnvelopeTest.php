<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

beforeEach(function (): void {
    Route::get('/v1/__test/success', static fn (): JsonResponse => response()->json(['ok' => true]));

    Route::get('/v1/__test/method', static fn (): JsonResponse => response()->json(['ok' => true]));

    Route::post('/v1/__test/validation', static function (Request $request): JsonResponse {
        $request->validate(['name' => ['required', 'string']]);

        return response()->json(['ok' => true]);
    });

    Route::get('/v1/__test/unauthenticated', static function (): never {
        throw new AuthenticationException;
    });

    Route::get('/v1/__test/forbidden', static function (): never {
        throw new AuthorizationException;
    });

    Route::get('/v1/__test/failure', static function (): never {
        throw new RuntimeException('secret-stack-sentinel; select * from users; C:\\private\\database.php');
    });
});

it('returns a D-012 error for an unknown v1 route', function (): void {
    /** @var TestCase $this */
    $response = $this->getJson('/v1/__test/missing');

    $response->assertNotFound()
        ->assertJson([
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'resource_missing',
                'message' => 'The requested resource was not found.',
                'param' => null,
            ],
        ])
        ->assertJsonCount(1)
        ->assertJsonCount(4, 'error');

    expectApiRequestId($response->headers->get('X-Request-Id'));
});

it('returns a D-012 error when a v1 route does not allow the method', function (): void {
    /** @var TestCase $this */
    $response = $this->postJson('/v1/__test/method');

    $response->assertMethodNotAllowed()
        ->assertJson([
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'method_not_allowed',
                'message' => 'The requested method is not allowed.',
                'param' => null,
            ],
        ])
        ->assertJsonCount(1)
        ->assertJsonCount(4, 'error');

    expectApiRequestId($response->headers->get('X-Request-Id'));
});

it('returns a validation error with the invalid parameter', function (): void {
    /** @var TestCase $this */
    $response = $this->postJson('/v1/__test/validation', []);

    $response->assertUnprocessable()
        ->assertJsonPath('error.type', 'invalid_request_error')
        ->assertJsonPath('error.code', 'invalid_request')
        ->assertJsonPath('error.param', 'name')
        ->assertJsonStructure(['error' => ['type', 'code', 'message', 'param']])
        ->assertJsonCount(1)
        ->assertJsonCount(4, 'error');

    expectApiRequestId($response->headers->get('X-Request-Id'));
});

it('returns an authentication error for an unauthenticated request', function (): void {
    /** @var TestCase $this */
    $response = $this->getJson('/v1/__test/unauthenticated');

    $response->assertUnauthorized()
        ->assertJson([
            'error' => [
                'type' => 'authentication_error',
                'code' => 'authentication_required',
                'message' => 'Authentication is required.',
                'param' => null,
            ],
        ])
        ->assertJsonCount(1)
        ->assertJsonCount(4, 'error');

    expectApiRequestId($response->headers->get('X-Request-Id'));
});

it('returns a permission error for a forbidden request', function (): void {
    /** @var TestCase $this */
    $response = $this->getJson('/v1/__test/forbidden');

    $response->assertForbidden()
        ->assertJson([
            'error' => [
                'type' => 'permission_error',
                'code' => 'permission_denied',
                'message' => 'You do not have permission to perform this action.',
                'param' => null,
            ],
        ])
        ->assertJsonCount(1)
        ->assertJsonCount(4, 'error');

    expectApiRequestId($response->headers->get('X-Request-Id'));
});

it('returns a sanitized api error for an unexpected exception', function (): void {
    /** @var TestCase $this */
    $response = $this->getJson('/v1/__test/failure');

    $response->assertInternalServerError()
        ->assertJson([
            'error' => [
                'type' => 'api_error',
                'code' => 'internal_error',
                'message' => 'An unexpected error occurred.',
                'param' => null,
            ],
        ])
        ->assertJsonCount(1)
        ->assertJsonCount(4, 'error');

    $content = $response->getContent();

    expect($content)->not->toContain(
        'secret-stack-sentinel',
        'select * from users',
        'C:\\private\\database.php',
        'Stack trace',
        'RuntimeException',
    );

    expectApiRequestId($response->headers->get('X-Request-Id'));
});

it('adds a request id to a successful v1 response', function (): void {
    /** @var TestCase $this */
    $response = $this->getJson('/v1/__test/success');

    $response->assertOk()->assertJson(['ok' => true]);

    expectApiRequestId($response->headers->get('X-Request-Id'));
});

it('generates a fresh request id for each response', function (): void {
    /** @var TestCase $this */
    $firstResponse = $this->withHeader('X-Request-Id', 'client-provided-id')->getJson('/v1/__test/success');
    $secondResponse = $this->getJson('/v1/__test/success');

    expectApiRequestId($firstResponse->headers->get('X-Request-Id'));
    expectApiRequestId($secondResponse->headers->get('X-Request-Id'));
    expect($firstResponse->headers->get('X-Request-Id'))->not->toBe('client-provided-id');
    expect($secondResponse->headers->get('X-Request-Id'))->not->toBe($firstResponse->headers->get('X-Request-Id'));
});
