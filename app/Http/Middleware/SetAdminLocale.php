<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetAdminLocale
{
    public const SESSION_KEY = 'admin_locale';

    public const COOKIE_KEY = 'admin_locale';

    /** @var list<string> */
    public const SUPPORTED = ['en', 'ar'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $this->resolveLocale($request);

        App::setLocale($locale);

        // Keep Carbon / Translator in sync for validation & dates.
        if (function_exists('locale_set_default')) {
            @locale_set_default($locale === 'ar' ? 'ar_AE.UTF-8' : 'en_US.UTF-8');
        }

        return $next($request);
    }

    public static function normalize(?string $locale): string
    {
        $locale = strtolower(trim((string) $locale));

        return in_array($locale, self::SUPPORTED, true) ? $locale : 'en';
    }

    private function resolveLocale(Request $request): string
    {
        // Prefer session (set by language switcher).
        if ($request->hasSession()) {
            $fromSession = $request->session()->get(self::SESSION_KEY);
            if (is_string($fromSession) && $fromSession !== '') {
                return self::normalize($fromSession);
            }
        }

        // Fallback cookie (survives some Livewire edge cases).
        $fromCookie = $request->cookie(self::COOKIE_KEY);
        if (is_string($fromCookie) && $fromCookie !== '') {
            $locale = self::normalize($fromCookie);
            if ($request->hasSession()) {
                $request->session()->put(self::SESSION_KEY, $locale);
            }

            return $locale;
        }

        return self::normalize((string) config('app.locale', 'en'));
    }
}
