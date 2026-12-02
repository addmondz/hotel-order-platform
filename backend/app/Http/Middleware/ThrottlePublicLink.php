<?php

namespace App\Http\Middleware;

use App\Support\PublicThrottle;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rate limits for the public packing pages (/o/{token} and /api/public/*):
 *  - per IP + token: `read` 60 a minute, `pack` (ticking items) 30 a minute, `page` 60 a minute;
 *  - per token across all IPs: 150 a minute (a client that rotates its source IP still hits a wall);
 *  - per IP, unknown or revoked tokens only: 10 misses (404) in 10 minutes, then further
 *    unknown-token requests from that IP get 429. Valid tokens are not blocked by misses.
 * Counters live in the database (PublicThrottle) so every worker shares them.
 */
class ThrottlePublicLink
{
    public const LIMITS = ['read' => 60, 'page' => 60, 'pack' => 30];

    /** Everything one token gets from all IPs together in a minute: a packing team of ~20 phones polling and ticking fits; a scraper spread over many IPs does not. */
    public const TOKEN_LIMIT = 150;

    public const MISSES = 10;

    public const MISS_WINDOW = 600;

    public function handle(Request $request, Closure $next, string $kind = 'read'): Response
    {
        $ip = (string) $request->ip();
        $token = (string) $request->route('token');
        $max = self::LIMITS[$kind] ?? 60;
        [$hits, $wait] = PublicThrottle::hit($kind.'|'.$ip.'|'.$token, 60);
        if ($hits > $max) {
            return $this->tooMany($request, $wait, $max, 0);
        }
        [$all, $allWait] = PublicThrottle::hit('token|'.$token, 60);
        if ($all > self::TOKEN_LIMIT) {
            return $this->tooMany($request, $allWait, self::TOKEN_LIMIT, 0);
        }

        // An IP over the unknown-token cap is only blocked on further unknown tokens.
        $missBucket = 'miss|'.$ip;
        if (PublicThrottle::peek($missBucket) >= self::MISSES && $this->unknownToken($token)) {
            return $this->tooMany($request, PublicThrottle::retryAfter($missBucket), self::MISSES, 0);
        }

        $response = $next($request);
        if ($response->getStatusCode() === 404) {
            [$misses, $missWait] = PublicThrottle::hit($missBucket, self::MISS_WINDOW);
            if ($misses > self::MISSES) {
                return $this->tooMany($request, $missWait, self::MISSES, 0);
            }
        }
        $response->headers->set('X-RateLimit-Limit', (string) $max);
        $response->headers->set('X-RateLimit-Remaining', (string) max(0, min($max - $hits, self::TOKEN_LIMIT - $all)));

        return $response;
    }

    private function tooMany(Request $request, int $wait, int $limit, int $remaining): Response
    {
        $headers = ['Retry-After' => (string) $wait, 'X-RateLimit-Limit' => (string) $limit, 'X-RateLimit-Remaining' => (string) $remaining,
            'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer'];
        if ($request->is('api/*')) {
            return response()->json(['message' => __('Too many requests. Try again in a minute.')], 429, $headers);
        }

        return response($this->page(), 429, $headers + ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** True when this token is not a real packing link (unknown, typo or revoked). */
    private function unknownToken(string $token): bool
    {
        $stored = DB::table('orders')->where('share_token', $token)->value('share_token');

        return $stored === null || ! hash_equals((string) $stored, $token);
    }

    /** Styled lock page for /o/* (same layout as an inactive link). */
    private function page(): string
    {
        $title = e(__('This link is not active'));
        $body = e(__('Too many requests, try again shortly.'));
        $lang = e(str_starts_with((string) app()->getLocale(), 'id') ? 'id' : 'en');

        return <<<HTML
<!doctype html>
<html lang="{$lang}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<meta name="referrer" content="no-referrer">
<title>{$title}</title>
<style>
  :root { color-scheme: light; font-family: Inter, system-ui, -apple-system, sans-serif; background: #f6f8f7; color: #1c2b27; }
  body { margin: 0; }
  main { display: grid; justify-items: center; gap: 8px; padding: 96px 24px; text-align: center; }
  .ic { display: grid; place-items: center; width: 72px; height: 72px; border-radius: 12px; background: #f3f5f4; color: #5e6d67; }
  h1 { margin: 8px 0 0; font-size: 24px; line-height: 32px; font-weight: 700; }
  p { margin: 0; max-width: 28rem; color: #5e6d67; font-size: 16px; line-height: 24px; }
</style>
</head>
<body>
<main>
  <span class="ic" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="34" height="34" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="15" width="24" height="16" rx="2"/><path d="M10 15V10a7 7 0 0 1 14 0v5"/></svg></span>
  <h1>{$title}</h1>
  <p>{$body}</p>
</main>
</body>
</html>
HTML;
    }
}
