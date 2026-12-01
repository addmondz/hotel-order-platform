<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Server messages follow the language chosen in the app (X-Locale), Indonesian by default. */
class SetLocale
{
    public const LOCALES = ['id', 'en'];

    public function handle(Request $request, Closure $next): Response
    {
        $wanted = strtolower((string) $request->header('X-Locale', ''));
        if (! in_array($wanted, self::LOCALES, true)) {
            $wanted = $request->getPreferredLanguage(self::LOCALES) ?? 'id';
            if (! $request->headers->has('Accept-Language')) {
                $wanted = 'id';
            }
        }
        app()->setLocale($wanted);

        return $next($request);
    }
}
