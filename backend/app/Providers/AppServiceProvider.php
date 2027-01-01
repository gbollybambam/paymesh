<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('dashboard-login', static function (Request $request): Limit {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return Limit::perMinute(5)->by(
                'dashboard-login:'.hash('sha256', $email).':'.$request->ip(),
            );
        });

        RateLimiter::for('dashboard-register', static function (Request $request): Limit {
            return Limit::perMinute(5)->by('dashboard-register:'.$request->ip());
        });

        RateLimiter::for('dashboard-forgot-password', static function (Request $request): array {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(3)->by('dashboard-forgot-email:'.hash('sha256', $email)),
                Limit::perMinute(5)->by('dashboard-forgot-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('dashboard-reset-password', static function (Request $request): Limit {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return Limit::perMinute(5)->by(
                'dashboard-reset-password:'.hash('sha256', $email).':'.$request->ip(),
            );
        });

        RateLimiter::for('dashboard-verification-resend', static function (Request $request): array {
            $email = mb_strtolower(trim((string) $request->input('email')));
            $userId = User::query()->where('email', $email)->value('id');
            $accountKey = $userId === null
                ? 'email:'.hash('sha256', $email)
                : 'user:'.$userId;

            return [
                Limit::perMinute(3)->by('dashboard-verification-account:'.$accountKey),
                Limit::perMinute(5)->by('dashboard-verification-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('dashboard-invitation-create', static function (Request $request): Limit {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');
            $merchant = (string) $request->route('merchant');

            return Limit::perHour(10)
                ->by('dashboard-invitation-create:'.$userId.':'.$merchant);
        });

        RateLimiter::for('dashboard-invitation-resend', static function (Request $request): Limit {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');
            $invitation = (string) $request->route('invitation');

            return Limit::perMinutes(15, 3)
                ->by('dashboard-invitation-resend:'.$userId.':'.$invitation);
        });

        RateLimiter::for('dashboard-invitation-accept', static function (Request $request): Limit {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');

            return Limit::perMinute(10)
                ->by('dashboard-invitation-accept:'.$userId.':'.$request->ip());
        });

        RateLimiter::for('dashboard-ownership-transfer', static function (Request $request): Limit {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');
            $merchant = (string) $request->route('merchant');

            return Limit::perHour(5)
                ->by('dashboard-ownership-transfer:'.$userId.':'.$merchant);
        });

        RateLimiter::for('dashboard-team-mutations', static function (Request $request): Limit {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');
            $merchant = (string) $request->route('merchant');

            return Limit::perMinute(20)
                ->by('dashboard-team-mutations:'.$userId.':'.$merchant);
        });

        RateLimiter::for('dashboard-reads', static function (Request $request): Limit {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');

            return Limit::perMinute(60)
                ->by('dashboard-reads:'.$userId);
        });

        RateLimiter::for('api-key-auth-failures', static function (Request $request): Limit {
            return Limit::perMinute(5)->by('api-key-auth-failures:'.($request->ip() ?? 'unknown'));
        });

        RateLimiter::for('dashboard-api-key-mutations', static function (Request $request): Limit {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');
            $merchant = (string) $request->route('merchant');

            return Limit::perHour(10)
                ->by('dashboard-api-key-mutations:'.$merchant.':'.$userId);
        });

        RateLimiter::for('api-key-traffic', static function (Request $request): Limit {
            $apiKey = $request->attributes->get('api_key');

            if ($apiKey instanceof ApiKey) {
                return Limit::perMinute(60)
                    ->by('api-key-traffic:'.$apiKey->merchant_id.':'.$apiKey->public_id);
            }

            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');
            $merchant = (string) $request->route('merchant');

            return Limit::perMinute(60)
                ->by('api-key-traffic:dashboard:'.$merchant.':'.$userId);
        });

        ResetPassword::createUrlUsing(static function (User $user, string $token): string {
            $url = rtrim((string) config('app.dashboard_url'), '/').'/reset-password';

            return $url.'?'.http_build_query([
                'token' => $token,
                'email' => $user->email,
            ]);
        });
    }
}
