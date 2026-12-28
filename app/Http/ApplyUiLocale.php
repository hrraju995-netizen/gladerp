<?php

declare(strict_types=1);

namespace App\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the user's selected UI locale ('en' or 'bn') from session or cookie.
 */
final class ApplyUiLocale
{
    private const SUPPORTED = ['en', 'bn'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = null;

        if ($request->hasSession()) {
            $sessionLocale = $request->session()->get('ui_locale');
            if (is_string($sessionLocale) && in_array($sessionLocale, self::SUPPORTED, true)) {
                $locale = $sessionLocale;
            }
        }

        if ($locale === null) {
            $cookieLocale = $request->cookie('glad_erp_locale');
            if (is_string($cookieLocale) && in_array($cookieLocale, self::SUPPORTED, true)) {
                $locale = $cookieLocale;
            }
        }

        if ($locale !== null) {
            app()->setLocale($locale);
        }

        return $next($request);
    }
}
