<?php

namespace App\Providers;

use App\Business\Auth\Factories\AuthProviderFactory;
use App\Business\Cache\CacheManager;
use App\Business\Cache\CacheMetrics;
use App\Business\Cache\L1Store;
use App\Business\Cache\SmartCache;
use App\Business\Presenters\OrderApiPresenter;
use App\Business\Presenters\UserApiPresenter;
use App\Business\Services\AuthService;
use App\Business\Services\CatalogService;
use App\Business\Services\CloudflareR2Service;
use App\Business\Services\DriverOrderService;
use App\Business\Services\DriverService;
use App\Business\Services\FileStorageService;
use App\Business\Services\LoyaltyPointsService;
use App\Business\Services\LoyaltyService;
use App\Business\Services\NotificationService;
use App\Business\Services\OrderService;
use App\Business\Services\PaymentService;
use App\Business\Services\PromoCodeService;
use App\Business\Services\SavedAddressService;
use App\Business\Services\StripePaymentGateway;
use App\Data\Models\DeliveryPreference;
use App\Data\Models\DeliverySpeed;
use App\Data\Models\Order;
use App\Data\Models\Service;
use App\Data\Models\ServiceTransportation;
use App\Events\OrderStatusChanged;
use App\Filament\Support\RushHelp;
use App\Http\Middleware\SetAdminLocale;
use App\Listeners\RefreshOrderSmartCache;
use App\Observers\CatalogCacheObserver;
use App\Observers\OrderCacheObserver;
use App\Observers\OrderOfferObserver;
use Filament\Forms\Components\Field;
use Filament\Tables\Actions\CreateAction;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Actions\ViewAction;
use Filament\Tables\Table;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AuthProviderFactory::class);
        $this->app->singleton(FileStorageService::class);
        $this->app->singleton(CloudflareR2Service::class);
        $this->app->singleton(L1Store::class, function () {
            return new L1Store(
                (string) config('rush_cache.l1.prefix', 'rush:l1:'),
                (string) config('rush_cache.l1.driver', 'array'),
            );
        });
        $this->app->singleton(CacheMetrics::class, function () {
            return new CacheMetrics((bool) config('rush_cache.metrics.enabled', true));
        });
        $this->app->singleton(CacheManager::class);
        $this->app->singleton(SmartCache::class);
        $this->app->singleton(CatalogService::class);
        $this->app->singleton(DriverService::class);
        $this->app->singleton(DriverOrderService::class);
        $this->app->singleton(StripePaymentGateway::class);
        $this->app->singleton(NotificationService::class);
        $this->app->singleton(LoyaltyService::class);
        $this->app->singleton(LoyaltyPointsService::class);
        $this->app->singleton(PromoCodeService::class);
        $this->app->singleton(PaymentService::class);
        $this->app->singleton(OrderApiPresenter::class);
        $this->app->singleton(UserApiPresenter::class);
        $this->app->singleton(AuthService::class);
        $this->app->singleton(OrderService::class);
        $this->app->singleton(SavedAddressService::class);
    }

    public function boot(): void
    {
        Event::listen(OrderStatusChanged::class, RefreshOrderSmartCache::class);

        $catalogObserver = CatalogCacheObserver::class;
        Service::observe($catalogObserver);
        ServiceTransportation::observe($catalogObserver);
        DeliveryPreference::observe($catalogObserver);
        DeliverySpeed::observe($catalogObserver);
        Order::observe([OrderCacheObserver::class, OrderOfferObserver::class]);

        Field::macro('rushHelp', function (string $en, string $ar) {
            /** @var Field $this */
            return $this->hintIcon(
                'heroicon-m-exclamation-circle',
                tooltip: RushHelp::tooltip($en, $ar),
            );
        });

        // Every field/column/entry/filter without its own ->label() gets a
        // translated one, so no English leaks into the Arabic dashboard.
        Field::configureUsing(fn (Field $c) => $c->label(fn () => \App\Filament\Support\AutoLabel::for($c->getName())));
        \Filament\Tables\Columns\Column::configureUsing(fn (\Filament\Tables\Columns\Column $c) => $c->label(fn () => \App\Filament\Support\AutoLabel::for($c->getName())));
        \Filament\Infolists\Components\Entry::configureUsing(fn (\Filament\Infolists\Components\Entry $c) => $c->label(fn () => \App\Filament\Support\AutoLabel::for($c->getName())));
        \Filament\Tables\Filters\BaseFilter::configureUsing(fn (\Filament\Tables\Filters\BaseFilter $c) => $c->label(fn () => \App\Filament\Support\AutoLabel::for($c->getName())));
        // Codes stored in the DB (card, sender, pending…) are shown translated.
        \Filament\Tables\Columns\TextColumn::configureUsing(fn (\Filament\Tables\Columns\TextColumn $c) => $c->formatStateUsing(fn ($state) => \App\Filament\Support\AutoLabel::value($state)));
        \Filament\Infolists\Components\TextEntry::configureUsing(fn (\Filament\Infolists\Components\TextEntry $c) => $c->formatStateUsing(fn ($state) => \App\Filament\Support\AutoLabel::value($state)));
        \Filament\Forms\Components\TextInput::configureUsing(fn (\Filament\Forms\Components\TextInput $c) => $c->formatStateUsing(fn ($state, \Filament\Forms\Components\TextInput $component) => $component->isDisabled() ? \App\Filament\Support\AutoLabel::value($state) : $state));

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
