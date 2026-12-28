<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Auth\DashboardVerifyEmail;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DashboardAuthService
{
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
        Password::sendResetLink(['email' => $email]);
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
                        'password' => Hash::make($password),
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
        $user = User::query()->where('email', $email)->first();

        if ($user !== null && $user->disabled_at === null && ! $user->hasVerifiedEmail()) {
            $user->notify(new DashboardVerifyEmail);
        }
    }
}
