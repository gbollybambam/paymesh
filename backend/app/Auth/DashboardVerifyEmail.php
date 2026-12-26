<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\URL;

class DashboardVerifyEmail extends VerifyEmail
{
    protected function verificationUrl(mixed $notifiable): string
    {
        return URL::temporarySignedRoute(
            'dashboard.auth.verify',
            now()->addMinutes((int) config('auth.verification.expire', 60)),
            [
                'id' => $notifiable->public_id,
                'hash' => sha1($notifiable->getEmailForVerification()),
            ],
        );
    }
}
