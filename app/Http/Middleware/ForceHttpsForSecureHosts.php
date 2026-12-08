<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * LiteSpeed serves HTTPS hostnames (HTTPS_HOSTS) and passes them to artisan serve over plain HTTP.
 * For those hosts every generated link must be https, or the browser blocks the assets.
 */
class ForceHttpsForSecureHosts
{
    public function handle(Request $request, Closure $next): Response
    {
        $hosts = array_filter(array_map('trim', explode(',', (string) config('app.https_hosts', ''))));
        if ($hosts !== [] && in_array(strtolower($request->getHost()), array_map('strtolower', $hosts), true)) {
            $request->server->set('HTTPS', 'on');
            $request->headers->set('X-Forwarded-Proto', 'https');
            URL::forceScheme('https');
        }

        return $next($request);
    }
}
