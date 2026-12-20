<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks French or English for API messages, emails and tickets:
 * the X-Locale header first, then Accept-Language, then the user's saved locale.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $supported = config('eventic.locales');

        $locale = $request->header('X-Locale')
            ?? $request->getPreferredLanguage($supported)
            ?? $request->user()?->locale;

        app()->setLocale(in_array($locale, $supported, true) ? $locale : config('app.locale'));

        return $next($request);
    }
}
