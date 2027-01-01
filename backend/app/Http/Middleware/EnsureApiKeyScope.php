<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ApiKey;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApiKeyScope
{
    public function handle(Request $request, Closure $next, string ...$requiredScopes): Response
    {
        $apiKey = $request->attributes->get('api_key');

        if (! $apiKey instanceof ApiKey) {
            throw new AuthenticationException;
        }

        if ($requiredScopes === []) {
            throw new AuthorizationException;
        }

        foreach ($requiredScopes as $requiredScope) {
            if ($requiredScope === ''
                || (! in_array('*', $apiKey->scopes, true)
                    && ! in_array($requiredScope, $apiKey->scopes, true))) {
                throw new AuthorizationException;
            }
        }

        return $next($request);
    }
}
