<?php

declare(strict_types=1);

use App\Http\Middleware\RequestId;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(RequestId::class);
        $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('v1', 'v1/*') || $request->expectsJson(),
        );

        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('v1', 'v1/*')) {
                return null;
            }

            $error = match (true) {
                $exception instanceof ValidationException => [
                    'status' => 422,
                    'type' => 'invalid_request_error',
                    'code' => 'invalid_request',
                    'message' => 'One or more request parameters are invalid.',
                    'param' => array_key_first($exception->errors()),
                ],
                $exception instanceof AuthenticationException => [
                    'status' => 401,
                    'type' => 'authentication_error',
                    'code' => 'authentication_required',
                    'message' => 'Authentication is required.',
                    'param' => null,
                ],
                $exception instanceof ThrottleRequestsException => [
                    'status' => 429,
                    'type' => 'rate_limit_error',
                    'code' => 'rate_limit_exceeded',
                    'message' => 'Too many requests. Please try again later.',
                    'param' => null,
                ],
                $exception instanceof InvalidSignatureException => [
                    'status' => 403,
                    'type' => 'permission_error',
                    'code' => 'permission_denied',
                    'message' => 'You do not have permission to perform this action.',
                    'param' => null,
                ],
                $exception instanceof AuthorizationException || $exception instanceof AccessDeniedHttpException => [
                    'status' => 403,
                    'type' => 'permission_error',
                    'code' => 'permission_denied',
                    'message' => 'You do not have permission to perform this action.',
                    'param' => null,
                ],
                $exception instanceof NotFoundHttpException => [
                    'status' => 404,
                    'type' => 'invalid_request_error',
                    'code' => 'resource_missing',
                    'message' => 'The requested resource was not found.',
                    'param' => null,
                ],
                $exception instanceof MethodNotAllowedHttpException => [
                    'status' => 405,
                    'type' => 'invalid_request_error',
                    'code' => 'method_not_allowed',
                    'message' => 'The requested method is not allowed.',
                    'param' => null,
                ],
                default => [
                    'status' => 500,
                    'type' => 'api_error',
                    'code' => 'internal_error',
                    'message' => 'An unexpected error occurred.',
                    'param' => null,
                ],
            };

            $status = $error['status'];
            unset($error['status']);

            return response()->json(['error' => $error], $status);
        });
    })->create();
