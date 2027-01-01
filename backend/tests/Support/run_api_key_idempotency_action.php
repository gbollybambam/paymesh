<?php

declare(strict_types=1);

use App\Http\Resources\Dashboard\ApiKeyResource;
use App\Models\Merchant;
use App\Models\User;
use App\Services\ApiKeys\ApiKeyService;
use App\Services\ApiKeys\IdempotencyService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($argc < 7) {
    exit(2);
}

$actorId = (int) $argv[1];
$merchantPublicId = $argv[2];
$idempotencyKey = $argv[3];
$payload = json_decode($argv[4], true, 512, JSON_THROW_ON_ERROR);
$readyPath = $argv[5];
$releasePath = $argv[6];
$operationStartedPath = $argv[7] ?? null;
$operationReleasePath = $argv[8] ?? null;

config([
    'api_keys.current_pepper_version' => 'v1',
    'api_keys.peppers' => ['v1' => 'test-api-key-pepper'],
]);

file_put_contents($readyPath, 'ready');
while (! file_exists($releasePath)) {
    usleep(1000);
}

$actor = User::query()->findOrFail($actorId);
$merchant = Merchant::query()->where('public_id', $merchantPublicId)->firstOrFail();
$request = Request::create(
    '/v1/dashboard/merchants/'.$merchantPublicId.'/api-keys',
    'POST',
    $payload,
    [],
    [],
    ['HTTP_IDEMPOTENCY_KEY' => $idempotencyKey],
);

try {
    $response = app(IdempotencyService::class)->execute(
        $merchant,
        false,
        $idempotencyKey,
        $payload,
        $request->method(),
        $request->path(),
        function () use (
            $actor,
            $merchant,
            $payload,
            $request,
            $operationStartedPath,
            $operationReleasePath,
        ): JsonResponse {
            if (is_string($operationStartedPath) && is_string($operationReleasePath)) {
                file_put_contents($operationStartedPath, 'started');
                while (! file_exists($operationReleasePath)) {
                    usleep(1000);
                }
            } else {
                usleep(100_000);
            }

            $created = app(ApiKeyService::class)->create($actor, $merchant, $payload);

            return response()->json([
                'data' => ApiKeyResource::make($created['api_key'], $created['secret'])->resolve($request),
            ], 201);
        },
    );

    echo json_encode([
        'result' => $response->headers->has('Idempotent-Replayed') ? 'replayed' : 'completed',
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    $errorCode = property_exists($exception, 'errorCode')
        ? (string) $exception->errorCode
        : 'unexpected_error';
    echo json_encode([
        'result' => $errorCode === 'idempotency_key_in_progress' ? 'in_progress' : 'conflict',
        'code' => $errorCode,
    ], JSON_THROW_ON_ERROR);
}
