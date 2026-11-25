<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetAdminLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;

class AdminLocaleController extends Controller
{
    public function __invoke(Request $request, string $locale): RedirectResponse
    {
        $locale = SetAdminLocale::normalize($locale);

        $request->session()->put(SetAdminLocale::SESSION_KEY, $locale);
        $request->session()->save();

        App::setLocale($locale);

        $redirectTo = url()->previous() ?: url('/admin');

        // Avoid looping back onto the locale route itself.
        if (str_contains($redirectTo, '/admin/locale/')) {
            $redirectTo = url('/admin');
        }

        return redirect()
            ->to($redirectTo)
            ->withCookie(
                Cookie::make(SetAdminLocale::COOKIE_KEY, $locale, 60 * 24 * 365, '/', null, false, false, false, 'lax')
            );
    }
}
