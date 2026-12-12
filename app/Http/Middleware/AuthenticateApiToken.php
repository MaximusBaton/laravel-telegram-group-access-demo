<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authorization: Bearer <token>. Wrong tokens are limited per IP address.
 */
final class AuthenticateApiToken
{
    public const MAX_FAILURES_PER_MINUTE = 10;

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $failures = 'api-auth-failures:'.$request->ip();

        if (RateLimiter::tooManyAttempts($failures, self::MAX_FAILURES_PER_MINUTE)) {
            return response()->json(['message' => 'Too many attempts.'], 429, ['Retry-After' => RateLimiter::availableIn($failures)]);
        }

        $plain = $request->bearerToken();
        $token = is_string($plain) && $plain !== '' ? ApiToken::findByPlain($plain) : null;

        if ($token === null) {
            RateLimiter::hit($failures, 60);

            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $token->update(['last_used_at' => now()]);
        $request->attributes->set('api_token_id', $token->id);

        return $next($request);
    }
}
