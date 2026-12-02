<?php

namespace App\Http\Middleware;

use App\Support\PublicThrottle;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rate limits for the public packing pages (/o/{token} and /api/public/*):
 *  - per IP + token: `read` 60 a minute, `pack` (ticking items) 30 a minute, `page` 60 a minute;
 *  - per IP across all tokens: 10 requests for unknown or revoked tokens (404) in 10 minutes,
 *    then every public request from that IP gets 429 until the window ends.
 * Counters live in the database (PublicThrottle) so every worker shares them.
 */
class ThrottlePublicLink
{
    public const LIMITS = ['read' => 60, 'page' => 60, 'pack' => 30];

    public const MISSES = 10;

    public const MISS_WINDOW = 600;

    public function handle(Request $request, Closure $next, string $kind = 'read'): Response
    {
        $ip = (string) $request->ip();
        $token = (string) $request->route('token');
        $missBucket = 'miss|'.$ip;
        if (PublicThrottle::peek($missBucket) >= self::MISSES) {
            return $this->tooMany($request, PublicThrottle::retryAfter($missBucket), self::MISSES, 0);
        }
        $max = self::LIMITS[$kind] ?? 60;
        [$hits, $wait] = PublicThrottle::hit($kind.'|'.$ip.'|'.$token, 60);
        if ($hits > $max) {
            return $this->tooMany($request, $wait, $max, 0);
        }

        $response = $next($request);
        if ($response->getStatusCode() === 404) {
            PublicThrottle::hit($missBucket, self::MISS_WINDOW);
        }
        $response->headers->set('X-RateLimit-Limit', (string) $max);
        $response->headers->set('X-RateLimit-Remaining', (string) max(0, $max - $hits));

        return $response;
    }

    private function tooMany(Request $request, int $wait, int $limit, int $remaining): Response
    {
        $headers = ['Retry-After' => (string) $wait, 'X-RateLimit-Limit' => (string) $limit, 'X-RateLimit-Remaining' => (string) $remaining,
            'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer'];
        $message = __('Too many requests. Try again in a minute.');
        if ($request->is('api/*')) {
            return response()->json(['message' => $message], 429, $headers);
        }

        return response('<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><title>429</title><p>'.e($message).'</p>', 429, $headers + ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
