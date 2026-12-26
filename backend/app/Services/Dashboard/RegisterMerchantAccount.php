<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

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
                    'public_id' => 'mrc_'.Str::random(32),
                    'name' => $data['merchant_name'],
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
