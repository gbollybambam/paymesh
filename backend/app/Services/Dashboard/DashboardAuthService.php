<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DashboardAuthService
{
    private const EMAIL_COOLDOWN_SECONDS = 60;

    public function login(Request $request, string $email, string $password): void
    {
        $user = User::query()->where('email', $email)->first();

        if ($user === null
            || ! Hash::check($password, $user->password)
            || $user->disabled_at !== null
            || ! $user->hasVerifiedEmail()) {
            Auth::guard('web')->logout();

            throw new AuthenticationException;
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
    }

    public function logout(Request $request): void
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    public function sendPasswordResetLink(string $email): void
    {
        DB::transaction(function () use ($email): void {
            $user = User::query()
                ->where('email', $email)
                ->whereNull('disabled_at')
                ->lockForUpdate()
                ->first();

            if ($user === null || $this->hasPendingOrRecentDelivery('dashboard.password_reset_email', $user->getKey())) {
                return;
            }

            $token = Password::broker()->createToken($user);
            $version = $this->nextOutboxVersion(
                'dashboard.password_reset_email',
                $user->getKey(),
                'dashboard-password-reset:'.$user->getKey().':',
            );

            DB::table('email_outbox')->insert([
                'idempotency_key' => 'dashboard-password-reset:'.$user->getKey().':v'.$version.':'.Str::uuid(),
                'job_type' => 'dashboard.password_reset_email',
                'user_id' => $user->getKey(),
                'payload' => json_encode([
                    'encrypted_token' => Crypt::encryptString($token),
                ], JSON_THROW_ON_ERROR),
                'attempts' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    /**
     * @param  array{email: string, token: string, password: string}  $data
     */
    public function resetPassword(array $data): void
    {
        $status = Password::reset(
            $data,
            function (CanResetPassword $resettable, string $password): void {
                if (! $resettable instanceof User) {
                    throw new \LogicException('The password broker returned an unsupported account.');
                }

                DB::transaction(function () use ($resettable, $password): void {
                    $resettable->forceFill([
                        'password' => $password,
                        'remember_token' => Str::random(60),
                    ])->save();

                    DB::table('sessions')->where('user_id', $resettable->getKey())->delete();
                });
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'token' => 'The password reset link is invalid or has expired.',
            ]);
        }
    }

    public function verifyEmail(string $publicId, string $hash): void
    {
        $user = User::query()->where('public_id', $publicId)->firstOrFail();

        if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            throw new AuthorizationException;
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }
    }

    public function resendVerification(string $email): void
    {
        DB::transaction(function () use ($email): void {
            $user = User::query()
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            if ($user === null || $user->disabled_at !== null || $user->hasVerifiedEmail()
                || $this->hasPendingOrRecentDelivery('dashboard.verify_email', $user->getKey())) {
                return;
            }

            $version = $this->nextOutboxVersion(
                'dashboard.verify_email',
                $user->getKey(),
                'dashboard-verification:'.$user->getKey().':',
            );

            DB::table('email_outbox')->insert([
                'idempotency_key' => 'dashboard-verification:'.$user->getKey().':v'.$version.':'.Str::uuid(),
                'job_type' => 'dashboard.verify_email',
                'user_id' => $user->getKey(),
                'payload' => json_encode([
                    'user_public_id' => $user->public_id,
                ], JSON_THROW_ON_ERROR),
                'attempts' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    private function hasPendingOrRecentDelivery(string $jobType, int $userId): bool
    {
        $query = DB::table('email_outbox')
            ->where('job_type', $jobType)
            ->where('user_id', $userId);

        if ((clone $query)->whereNull('sent_at')->whereNull('failed_at')->exists()) {
            return true;
        }

        $createdAt = $query->orderByDesc('id')->value('created_at');

        return is_string($createdAt)
            && now()->lessThan(Carbon::parse($createdAt)->addSeconds(self::EMAIL_COOLDOWN_SECONDS));
    }

    private function nextOutboxVersion(string $jobType, int $userId, string $keyPrefix): int
    {
        $maxVersion = 0;
        $keys = DB::table('email_outbox')
            ->where('job_type', $jobType)
            ->where('user_id', $userId)
            ->where('idempotency_key', 'like', $keyPrefix.'v%')
            ->pluck('idempotency_key');
        $pattern = '/^'.preg_quote($keyPrefix, '/').'v([1-9][0-9]*)(?::|$)/';

        foreach ($keys as $key) {
            if (! is_string($key) || preg_match($pattern, $key, $matches) !== 1) {
                continue;
            }

            $version = filter_var($matches[1], FILTER_VALIDATE_INT);

            if (is_int($version)) {
                $maxVersion = max($maxVersion, $version);
            }
        }

        return $maxVersion + 1;
    }
}
