<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser hardening for every response: no framing by other sites, no MIME
 * sniffing, same-origin referrers and a Content-Security-Policy that only allows
 * this site's own scripts. The SPA shell has one small inline script (theme and
 * language before first paint); its hash is added to the policy as served, so
 * the policy follows the built index.html without a manual list.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        $scripts = ["'self'"];
        if (str_contains((string) $headers->get('Content-Type'), 'text/html')) {
            $body = (string) $response->getContent();
            if (preg_match_all('#<script(?![^>]*\bsrc=)[^>]*>(.*?)</script>#s', $body, $matches)) {
                foreach ($matches[1] as $code) {
                    $scripts[] = "'sha256-".base64_encode(hash('sha256', $code, true))."'";
                }
            }
        }
        $policy = implode('; ', [
            "default-src 'self'",
            'script-src '.implode(' ', array_unique($scripts)),
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);

        $set = [
            'Content-Security-Policy' => $policy,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        ];
        // Browsers ignore COOP on plain HTTP (and log a console error), so it goes out with HSTS only over HTTPS.
        if ($request->isSecure()) {
            $set['Cross-Origin-Opener-Policy'] = 'same-origin';
            $set['Strict-Transport-Security'] = 'max-age=31536000';
        }
        foreach ($set as $name => $value) {
            if (! $headers->has($name)) {
                $headers->set($name, $value);
            }
        }

        return $response;
    }
}
