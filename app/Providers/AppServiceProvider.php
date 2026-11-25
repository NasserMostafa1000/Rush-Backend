<?php

namespace App\Providers;

use App\Business\Auth\Factories\AuthProviderFactory;
use App\Business\Services\AuthService;
use App\Business\Services\CloudflareR2Service;
use App\Business\Services\DriverOrderService;
use App\Business\Services\DriverService;
use App\Business\Services\LoyaltyService;
use App\Business\Services\NotificationService;
use App\Business\Services\OrderService;
use App\Business\Services\PaymentService;
use App\Business\Services\PromoCodeService;
use App\Business\Services\SavedAddressService;
use App\Business\Services\StripePaymentGateway;
use App\Filament\Support\RushHelp;
use App\Http\Middleware\SetAdminLocale;
use Filament\Forms\Components\Field;
use Filament\Tables\Actions\CreateAction;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Actions\ViewAction;
use Filament\Tables\Table;
use Illuminate\Support\Facades\App;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AuthProviderFactory::class);
        $this->app->singleton(CloudflareR2Service::class);
        $this->app->singleton(DriverService::class);
        $this->app->singleton(DriverOrderService::class);
        $this->app->singleton(StripePaymentGateway::class);
        $this->app->singleton(NotificationService::class);
        $this->app->singleton(LoyaltyService::class);
        $this->app->singleton(PromoCodeService::class);
        $this->app->singleton(PaymentService::class);
        $this->app->singleton(AuthService::class);
        $this->app->singleton(OrderService::class);
        $this->app->singleton(SavedAddressService::class);
    }

    public function boot(): void
    {
        Field::macro('rushHelp', function (string $en, string $ar) {
            /** @var Field $this */
            return $this->hintIcon(
                'heroicon-m-exclamation-circle',
                tooltip: RushHelp::tooltip($en, $ar),
            );
        });

        Table::configureUsing(function (Table $table): void {
            $table->actionsColumnLabel(fn (): string => __('admin.fields.actions'));
        });

        ViewAction::configureUsing(function (ViewAction $action): void {
            $action->label(fn (): string => __('admin.actions.view'))->button();
        });

        EditAction::configureUsing(function (EditAction $action): void {
            $action->label(fn (): string => __('admin.actions.edit'))->button();
        });

        DeleteAction::configureUsing(function (DeleteAction $action): void {
            $action->label(fn (): string => __('admin.actions.delete'))->button();
        });

        CreateAction::configureUsing(function (CreateAction $action): void {
            $action->label(fn (): string => __('admin.actions.create'));
        });

        // Ensure locale is applied even on early Livewire/Filament boot paths.
        $this->app->booted(function () {
            if (! $this->app->runningInConsole() && $this->app->bound('request')) {
                $request = request();
                if ($request->hasSession()) {
                    $locale = SetAdminLocale::normalize(
                        (string) $request->session()->get(
                            SetAdminLocale::SESSION_KEY,
                            $request->cookie(SetAdminLocale::COOKIE_KEY, config('app.locale', 'en'))
                        )
                    );
                    App::setLocale($locale);
                }
            }
        });
    }
}


