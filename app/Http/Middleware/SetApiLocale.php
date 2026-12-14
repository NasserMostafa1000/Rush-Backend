<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetApiLocale
{
    /** @var list<string> */
    public const SUPPORTED = ['en', 'ar'];

    public function handle(Request $request, Closure $next): Response
    {
        $raw = strtolower(substr((string) $request->header('Accept-Language', 'en'), 0, 2));
        App::setLocale(in_array($raw, self::SUPPORTED, true) ? $raw : 'en');

        $response = $next($request);

        // The app's current language is the truth: keep the saved one (used
        // for push notifications) equal to it, so pushes never come in the
        // other language after the user switches.
        // The explicit language endpoint sets it from its body instead.
        if ($request->hasHeader('Accept-Language') && in_array($raw, self::SUPPORTED, true)
            && ! $request->is('api/*/auth/language')) {
            $user = $request->user();
            if ($user && $user->preferred_language !== $raw) {
                rescue(fn () => $user->forceFill(['preferred_language' => $raw])->saveQuietly());
            }
        }

        return $response;
    }
}
