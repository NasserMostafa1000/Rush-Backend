<?php

namespace App\Providers\Filament;

use App\Filament\Pages\ChangePassword;
use App\Filament\Pages\Dashboard;
use App\Http\Middleware\SetAdminLocale;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\MenuItem;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->brandName(fn () => __('admin.brand'))
            ->favicon('/favicon.ico')
            ->colors([
                'primary' => Color::hex('#6B9608'),
                'danger' => Color::hex('#DC2626'),
                'success' => Color::hex('#16A34A'),
                'warning' => Color::hex('#F59E0B'),
                'info' => Color::hex('#2563EB'),
                'gray' => Color::Zinc,
            ])
            ->sidebarCollapsibleOnDesktop()
            ->spa()
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                function (): HtmlString {
                    $links = '';
                    foreach (['css/rush-admin.css', 'css/rush-driver-card.css'] as $rel) {
                        $path = public_path($rel);
                        $version = is_file($path) ? (string) filemtime($path) : (string) time();
                        $links .= '<link rel="stylesheet" href="'.e(asset($rel).'?v='.$version).'">';
                    }

                    // novalidate: block browser English HTML5 errors; use Laravel/Filament locale messages instead.
                    return new HtmlString(
                        $links
                        .'<script>(function(){const apply=()=>document.querySelectorAll("form").forEach((f)=>f.setAttribute("novalidate","novalidate"));'
                        .'document.addEventListener("DOMContentLoaded",apply);'
                        .'document.addEventListener("livewire:navigated",apply);'
                        .'document.addEventListener("livewire:init",()=>{if(window.Livewire){Livewire.hook("morph.updated",()=>apply());}});'
                        .'new MutationObserver(apply).observe(document.documentElement,{childList:true,subtree:true});'
                        .'})();</script>'
                    );
                },
            )
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): string => Blade::render('@include(\'filament.hooks.attention-bell\')'),
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_START,
                fn (): string => Blade::render('@include(\'filament.hooks.locale-switcher\')'),
            )
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE,
                fn (): string => Blade::render('@include(\'filament.hooks.locale-switcher\')'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                // Hidden for now: set RUSH_ADMIN_AI=true to bring the Ask AI drawer back.
                fn (): string => config('rush.admin_ai_enabled') ? Blade::render('@include(\'filament.hooks.ask-ai-drawer\')') : '',
            )
            ->userMenuItems([
                'change-password' => MenuItem::make()
                    ->label(fn (): string => __('admin.nav.change_password'))
                    ->url(fn (): string => ChangePassword::getUrl())
                    ->icon('heroicon-o-key')
                    ->sort(-30),
                'locale-en' => MenuItem::make()
                    ->label(fn (): string => __('admin.switch_to_en'))
                    ->url(fn (): string => route('admin.locale', ['locale' => 'en']))
                    ->icon('heroicon-o-language')
                    ->sort(-20),
                'locale-ar' => MenuItem::make()
                    ->label(fn (): string => __('admin.switch_to_ar'))
                    ->url(fn (): string => route('admin.locale', ['locale' => 'ar']))
                    ->icon('heroicon-o-language')
                    ->sort(-19),
            ])
            ->navigationGroups([
                NavigationGroup::make(fn () => __('admin.groups.overview')),
                NavigationGroup::make(fn () => __('admin.groups.people')),
                NavigationGroup::make(fn () => __('admin.groups.operations')),
                NavigationGroup::make(fn () => __('admin.groups.finance')),
                NavigationGroup::make(fn () => __('admin.groups.catalog')),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                SetAdminLocale::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
