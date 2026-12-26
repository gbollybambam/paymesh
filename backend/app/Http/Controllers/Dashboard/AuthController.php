<?php

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Auth\DashboardVerifyEmail;
use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\EmailRequest;
use App\Http\Requests\Dashboard\LoginRequest;
use App\Http\Requests\Dashboard\RegisterRequest;
use App\Http\Requests\Dashboard\ResetPasswordRequest;
use App\Services\Dashboard\DashboardAuthService;
use App\Services\Dashboard\RegisterMerchantAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function register(RegisterRequest $request, RegisterMerchantAccount $registration): JsonResponse
    {
        $user = $registration->register($request->registrationData());
        $user?->notify(new DashboardVerifyEmail);

        return response()->json([
            'message' => 'If the email can be registered, check your inbox for next steps.',
        ]);
    }

    public function login(LoginRequest $request, DashboardAuthService $auth): JsonResponse
    {
        $auth->login($request, $request->string('email')->toString(), $request->string('password')->toString());

        return response()->json(['authenticated' => true]);
    }

    public function logout(Request $request, DashboardAuthService $auth): JsonResponse
    {
        $auth->logout($request);

        return response()->json(['authenticated' => false]);
    }

    public function forgotPassword(EmailRequest $request, DashboardAuthService $auth): JsonResponse
    {
        $auth->sendPasswordResetLink($request->string('email')->toString());

        return response()->json([
            'message' => 'If the account exists, password reset instructions will be sent.',
        ]);
    }

    public function resetPassword(ResetPasswordRequest $request, DashboardAuthService $auth): JsonResponse
    {
        $auth->resetPassword($request->resetData());

        return response()->json(['message' => 'Your password has been reset.']);
    }

    public function resendVerification(EmailRequest $request, DashboardAuthService $auth): JsonResponse
    {
        $auth->resendVerification($request->string('email')->toString());

        return response()->json([
            'message' => 'If the account requires verification, instructions will be sent.',
        ]);
    }

    public function verifyEmail(string $id, string $hash, DashboardAuthService $auth): JsonResponse
    {
        $auth->verifyEmail($id, $hash);

        return response()->json(['message' => 'Email address verified.']);
    }
}
