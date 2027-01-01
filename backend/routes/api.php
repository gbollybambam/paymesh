<?php

declare(strict_types=1);

use App\Http\Controllers\Dashboard\ApiKeyController;
use App\Http\Controllers\Dashboard\AuthController;
use App\Http\Controllers\Dashboard\MerchantController;
use App\Http\Controllers\Dashboard\MerchantInvitationController;
use App\Http\Controllers\Dashboard\MerchantTeamController;
use Illuminate\Support\Facades\Route;

Route::prefix('dashboard/auth')->name('dashboard.auth.')->group(function (): void {
    Route::post('/register', [AuthController::class, 'register'])
        ->middleware('throttle:dashboard-register')
        ->name('register');
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:dashboard-login')
        ->name('login');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:dashboard-forgot-password')
        ->name('forgot-password');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:dashboard-reset-password')
        ->name('reset-password');
    Route::post('/email/verification-notification', [AuthController::class, 'resendVerification'])
        ->middleware('throttle:dashboard-verification-resend')
        ->name('verification-resend');
    Route::get('/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
        ->middleware('signed')
        ->name('verify');
    Route::post('/logout', [AuthController::class, 'logout'])
        ->middleware('auth:sanctum')
        ->name('logout');
});

Route::middleware('auth:sanctum')->prefix('dashboard')->name('dashboard.')->group(function (): void {
    Route::prefix('merchants/{merchant}/api-keys')->name('merchants.api-keys.')->group(function (): void {
        Route::get('/', [ApiKeyController::class, 'index'])
            ->middleware('throttle:api-key-traffic')
            ->name('index');
        Route::post('/', [ApiKeyController::class, 'store'])
            ->middleware('throttle:dashboard-api-key-mutations')
            ->name('store');
        Route::delete('/{api_key}', [ApiKeyController::class, 'destroy'])
            ->middleware('throttle:dashboard-api-key-mutations')
            ->name('destroy');
        Route::post('/{api_key}/rotate', [ApiKeyController::class, 'rotate'])
            ->middleware('throttle:dashboard-api-key-mutations')
            ->name('rotate');
    });

    Route::get('/merchants', [MerchantController::class, 'index'])
        ->middleware('throttle:dashboard-reads')
        ->name('merchants.index');
    Route::get('/merchants/{merchant}', [MerchantController::class, 'show'])
        ->middleware('throttle:dashboard-reads')
        ->name('merchants.show');

    Route::get('/merchants/{merchant}/team', [MerchantTeamController::class, 'index'])
        ->middleware('throttle:dashboard-reads')
        ->name('merchants.team.index');
    Route::delete('/merchants/{merchant}/team/me', [MerchantTeamController::class, 'leave'])
        ->middleware('throttle:dashboard-team-mutations')
        ->name('merchants.team.leave');
    Route::patch('/merchants/{merchant}/team/{user}', [MerchantTeamController::class, 'update'])
        ->middleware('throttle:dashboard-team-mutations')
        ->name('merchants.team.update');
    Route::delete('/merchants/{merchant}/team/{user}', [MerchantTeamController::class, 'destroy'])
        ->middleware('throttle:dashboard-team-mutations')
        ->name('merchants.team.destroy');
    Route::post('/merchants/{merchant}/ownership-transfers', [MerchantTeamController::class, 'transferOwnership'])
        ->middleware('throttle:dashboard-ownership-transfer')
        ->name('merchants.ownership.transfer');

    Route::post('/merchants/{merchant}/invitations', [MerchantInvitationController::class, 'store'])
        ->middleware('throttle:dashboard-invitation-create')
        ->name('merchants.invitations.store');
    Route::post('/merchants/{merchant}/invitations/{invitation}/resend', [MerchantInvitationController::class, 'resend'])
        ->middleware('throttle:dashboard-invitation-resend')
        ->name('merchants.invitations.resend');
    Route::post('/merchants/{merchant}/invitations/{invitation}/accept', [MerchantInvitationController::class, 'accept'])
        ->middleware('throttle:dashboard-invitation-accept')
        ->name('merchants.invitations.accept');
});
