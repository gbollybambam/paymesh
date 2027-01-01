<?php

declare(strict_types=1);

namespace App\Services\ApiKeys;

use App\Exceptions\MerchantOperationConflict;
use App\Models\Merchant;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class IdempotencyService
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function execute(
        Merchant $merchant,
        bool $livemode,
        string $idempotencyKey,
        array $payload,
        string $method,
        string $path,
        Closure $operation,
    ): JsonResponse {
        $scope = [
            'merchant_id' => $merchant->getKey(),
            'livemode' => $livemode,
            'method' => strtoupper($method),
            'path' => $path,
            'key_digest' => hash('sha256', $idempotencyKey),
        ];
        $payloadHash = hash('sha256', json_encode(
            $this->canonicalize($payload),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));
        $claim = $this->claim($scope, $payloadHash);

        if ($claim['status'] === 'replay') {
            return $this->replay($claim['response_body'], $claim['response_status']);
        }

        $completed = false;

        try {
            $response = DB::transaction(function () use ($scope, $payloadHash, $claim, $operation): JsonResponse {
                $record = $this->query($scope)->lockForUpdate()->first();

                if ($record === null) {
                    throw new LogicException('The API idempotency claim could not be loaded.');
                }

                if ($record->status === 'completed') {
                    return $this->replay(
                        (string) $record->response_body,
                        (int) $record->response_status,
                    );
                }

                if (! is_string($record->claim_token)
                    || ! hash_equals($record->claim_token, $claim['claim_token'])) {
                    throw $this->inProgressConflict();
                }

                if (! is_string($record->payload_hash)
                    || ! hash_equals($record->payload_hash, $payloadHash)) {
                    throw $this->mismatchConflict();
                }

                $response = $operation();
                $content = $response->getContent();

                if (! is_string($content)) {
                    throw new LogicException('The idempotent API response could not be serialized.');
                }

                $this->query($scope)->update([
                    'status' => 'completed',
                    'claim_token' => null,
                    'lease_expires_at' => null,
                    'response_status' => $response->getStatusCode(),
                    'response_body' => Crypt::encryptString($content),
                    'updated_at' => now(),
                ]);

                return $response;
            });
            $completed = true;

            return $response;
        } finally {
            if (! $completed) {
                $this->query($scope)
                    ->where('status', 'in_progress')
                    ->where('claim_token', $claim['claim_token'])
                    ->update(['lease_expires_at' => now()]);
            }
        }
    }

    /**
     * @param  array{merchant_id: int, livemode: bool, method: string, path: string, key_digest: string}  $scope
     * @return array{status: 'owner', claim_token: string}|array{status: 'replay', response_body: string, response_status: int}
     */
    private function claim(array $scope, string $payloadHash): array
    {
        return DB::transaction(function () use ($scope, $payloadHash): array {
            $claimToken = (string) Str::uuid();
            $now = now();
            $this->query($scope)->insertOrIgnore([
                ...$scope,
                'payload_hash' => $payloadHash,
                'status' => 'in_progress',
                'claim_token' => $claimToken,
                'lease_expires_at' => $now->copy()->addSeconds(30),
                'response_status' => null,
                'response_body' => null,
                'expires_at' => $now->copy()->addHours(24),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $record = $this->query($scope)->first();

            if ($record === null) {
                throw new LogicException('The API idempotency claim could not be created.');
            }

            if (is_string($record->claim_token) && hash_equals($record->claim_token, $claimToken)) {
                return ['status' => 'owner', 'claim_token' => $claimToken];
            }

            if (is_string($record->expires_at) && Carbon::parse($record->expires_at)->greaterThan($now)) {
                if (! is_string($record->payload_hash) || ! hash_equals($record->payload_hash, $payloadHash)) {
                    throw $this->mismatchConflict();
                }

                if ($record->status === 'completed') {
                    return $this->completedClaim($record);
                }

                if (is_string($record->response_body) && is_numeric($record->response_status)) {
                    return $this->recoverClaim($scope, $payloadHash, $claimToken, $now);
                }

                if (is_string($record->lease_expires_at)
                    && Carbon::parse($record->lease_expires_at)->greaterThan($now)) {
                    throw $this->inProgressConflict();
                }
            }

            return $this->recoverClaim($scope, $payloadHash, $claimToken, $now);
        });
    }

    /**
     * @param  array{merchant_id: int, livemode: bool, method: string, path: string, key_digest: string}  $scope
     * @return array{status: 'owner', claim_token: string}|array{status: 'replay', response_body: string, response_status: int}
     */
    private function recoverClaim(array $scope, string $payloadHash, string $claimToken, Carbon $now): array
    {
        $record = $this->query($scope)->lockForUpdate()->first();

        if ($record === null) {
            throw new LogicException('The API idempotency claim could not be loaded.');
        }

        if (is_string($record->claim_token) && hash_equals($record->claim_token, $claimToken)) {
            return ['status' => 'owner', 'claim_token' => $claimToken];
        }

        if (! is_string($record->expires_at) || Carbon::parse($record->expires_at)->lessThanOrEqualTo($now)) {
            $this->query($scope)->update([
                'payload_hash' => $payloadHash,
                'status' => 'in_progress',
                'claim_token' => $claimToken,
                'lease_expires_at' => $now->copy()->addSeconds(30),
                'response_status' => null,
                'response_body' => null,
                'expires_at' => $now->copy()->addHours(24),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return ['status' => 'owner', 'claim_token' => $claimToken];
        }

        if (! is_string($record->payload_hash) || ! hash_equals($record->payload_hash, $payloadHash)) {
            throw $this->mismatchConflict();
        }

        if ($record->status === 'completed') {
            return $this->completedClaim($record);
        }

        if (is_string($record->response_body) && is_numeric($record->response_status)) {
            $this->query($scope)->update([
                'status' => 'completed',
                'claim_token' => null,
                'lease_expires_at' => null,
                'updated_at' => $now,
            ]);

            return $this->completedClaim($record);
        }

        if (is_string($record->lease_expires_at)
            && Carbon::parse($record->lease_expires_at)->greaterThan($now)) {
            throw $this->inProgressConflict();
        }

        $this->query($scope)->update([
            'claim_token' => $claimToken,
            'lease_expires_at' => $now->copy()->addSeconds(30),
            'updated_at' => $now,
        ]);

        return ['status' => 'owner', 'claim_token' => $claimToken];
    }

    /**
     * @return array{status: 'replay', response_body: string, response_status: int}
     */
    private function completedClaim(\stdClass $record): array
    {
        if (! is_string($record->response_body) || ! is_numeric($record->response_status)) {
            throw new LogicException('The completed API idempotency response is incomplete.');
        }

        return [
            'status' => 'replay',
            'response_body' => $record->response_body,
            'response_status' => (int) $record->response_status,
        ];
    }

    private function replay(string $encryptedBody, int $status): JsonResponse
    {
        $decryptedBody = Crypt::decryptString($encryptedBody);

        try {
            $body = json_decode($decryptedBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new LogicException('The saved API idempotency response is invalid.', 0, $exception);
        }

        if (! is_array($body)) {
            throw new LogicException('The saved API idempotency response is invalid.');
        }

        return response()->json($body, $status)->header('Idempotent-Replayed', 'true');
    }

    /**
     * @param  array<int|string, mixed>  $value
     * @return array<int|string, mixed>
     */
    private function canonicalize(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    /**
     * @param  array{merchant_id: int, livemode: bool, method: string, path: string, key_digest: string}  $scope
     */
    private function query(array $scope): Builder
    {
        return DB::table('api_idempotency_records')->where($scope);
    }

    private function mismatchConflict(): MerchantOperationConflict
    {
        return new MerchantOperationConflict(
            'idempotency_key_mismatch',
            'This idempotency key was already used with a different request.',
        );
    }

    private function inProgressConflict(): MerchantOperationConflict
    {
        return new MerchantOperationConflict(
            'idempotency_key_in_progress',
            'A request using this idempotency key is already in progress.',
        );
    }
}
