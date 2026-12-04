<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyVercelCronSecret
{
    private const SECRET_PATTERN = '/\A[a-fA-F0-9]{64}\z/D';

    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('services.vercel.cron_secret');

        if (! is_string($secret) || preg_match(self::SECRET_PATTERN, $secret) !== 1) {
            return new JsonResponse([
                'success' => false,
                'message' => 'Scheduler authentication is not configured.',
            ], 503);
        }

        $authorization = $request->header('Authorization');

        if (! is_string($authorization) || ! hash_equals('Bearer '.$secret, $authorization)) {
            return new JsonResponse([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        return $next($request);
    }
}
