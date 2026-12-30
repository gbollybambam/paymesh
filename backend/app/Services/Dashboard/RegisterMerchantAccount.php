<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Enums\MerchantRole;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RegisterMerchantAccount
{
    /**
     * @param  array{name: string, merchant_name: string, email: string, password: string}  $data
     */
    public function register(array $data): ?User
    {
        if (User::query()->where('email', $data['email'])->exists()) {
            return null;
        }

        try {
            return DB::transaction(function () use ($data): User {
                $user = User::query()->create([
                    'public_id' => 'usr_'.Str::random(32),
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => $data['password'],
                ]);

                $user->merchants()->create([
                    'public_id' => 'mer_'.Str::random(32),
                    'name' => $data['merchant_name'],
                ], ['role' => MerchantRole::Owner->value]);

                DB::table('email_outbox')->insert([
                    'idempotency_key' => 'verify_email:'.$user->getKey(),
                    'job_type' => 'dashboard.verify_email',
                    'user_id' => $user->getKey(),
                    'payload' => json_encode(
                        ['user_public_id' => $user->public_id],
                        JSON_THROW_ON_ERROR,
                    ),
                    'attempts' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return $user;
            });
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) !== '23505'
                || ! str_contains($exception->getMessage(), 'users_email_unique')) {
                throw $exception;
            }

            return null;
        }
    }
}
