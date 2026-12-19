<?php

namespace App\Filament\Pages;

use App\Business\Exceptions\ApiException;
use App\Business\Services\OrderAssignmentService;
use App\Business\Support\DriverQueue;
use App\Data\Models\DeliverySpeed;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Filament\Resources\OrderResource;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Open orders and who has them. The admin can give an order to a driver,
 * or move it to another one, by searching drivers by name or phone.
 */
class OrderAssignment extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?int $navigationSort = 2;

    protected static string $view = 'filament.pages.order-assignment';

    public static function getNavigationLabel(): string
    {
        return __('admin.assign.title');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.operations');
    }

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return __('admin.assign.title');
    }

    public function getSubheading(): ?string
    {
        return __('admin.assign.subtitle');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                Order::query()
                    ->with(['user', 'driver.driverProfile', 'status', 'service', 'details.transportation'])
                    ->whereIn('status_id', [
                        OrderStatus::AWAITING_DRIVER,
                        OrderStatus::DRIVER_ASSIGNED,
                        OrderStatus::PICKED_UP,
                    ])
            )
            ->poll('15s')
            ->defaultSort('ordered_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label(__('admin.fields.id'))
                    ->searchable()
                    ->copyable()
                    ->url(fn (Order $o) => OrderResource::getUrl('view', ['record' => $o])),
                Tables\Columns\TextColumn::make('user.name')
                    ->label(__('admin.fields.customer'))
                    ->searchable(),
                Tables\Columns\TextColumn::make('speed')
                    ->label(__('admin.assign.speed'))
                    ->badge()
                    ->state(fn (Order $o) => DriverQueue::isRush($o)
                        ? __('admin.assign.rush')
                        : __('admin.assign.standard'))
                    ->color(fn (Order $o) => DriverQueue::isRush($o) ? 'danger' : 'gray'),
                Tables\Columns\TextColumn::make('vehicle')
                    ->label(__('admin.assign.vehicle'))
                    ->state(fn (Order $o) => $o->details
                        ->map(fn ($d) => $d->transportation?->code === 'car'
                            ? __('admin.assign.car')
                            : __('admin.assign.motorcycle'))
                        ->unique()
                        ->implode('، ')),
                Tables\Columns\TextColumn::make('status_id')
                    ->label(__('admin.fields.status'))
                    ->badge()
                    ->formatStateUsing(fn ($state) => __('admin.order_status.'.OrderStatus::codeFromId((int) $state)))
                    ->color(fn ($state) => match ((int) $state) {
                        OrderStatus::AWAITING_DRIVER => 'warning',
                        OrderStatus::PICKED_UP => 'success',
                        default => 'info',
                    }),
                Tables\Columns\TextColumn::make('driver.name')
                    ->label(__('admin.assign.assigned_to'))
                    ->placeholder(__('admin.assign.nobody'))
                    ->description(fn (Order $o) => $o->driver
                        ? ($o->driver->driverProfile?->is_online
                            ? __('admin.assign.online')
                            : __('admin.assign.offline'))
                        : null)
                    ->searchable(),
                Tables\Columns\TextColumn::make('ordered_at')
                    ->label(__('admin.fields.ordered_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status_id')
                    ->label(__('admin.fields.status'))
                    ->options([
                        OrderStatus::AWAITING_DRIVER => __('admin.order_status.awaiting_driver'),
                        OrderStatus::DRIVER_ASSIGNED => __('admin.order_status.driver_assigned'),
                        OrderStatus::PICKED_UP => __('admin.order_status.picked_up'),
                    ]),
                Tables\Filters\TernaryFilter::make('driver_id')
                    ->label(__('admin.assign.has_driver'))
                    ->nullable(),
                Tables\Filters\Filter::make('rush')
                    ->label(__('admin.assign.rush'))
                    ->query(fn (Builder $q) => $q->whereHas('details', fn ($d) => $d->where('delivery_speed_id', DeliverySpeed::RUSH))),
            ])
            ->actions([
                Tables\Actions\Action::make('assign')
                    ->label(fn (Order $o) => $o->driver_id ? __('admin.assign.reassign') : __('admin.assign.assign'))
                    ->icon('heroicon-o-user-plus')
                    ->color('primary')
                    ->visible(fn (Order $o) => OrderAssignmentService::canAssign($o))
                    ->modalHeading(fn (Order $o) => __('admin.assign.modal', ['id' => $o->id]))
                    ->modalDescription(__('admin.assign.modal_help'))
                    ->form(fn (Order $o) => [
                        Forms\Components\Select::make('driver_id')
                            ->label(__('admin.assign.driver'))
                            ->placeholder(__('admin.assign.search'))
                            ->searchable()
                            ->required()
                            ->options(fn () => $this->driverOptions($o))
                            ->getSearchResultsUsing(fn (string $search) => $this->driverOptions($o, $search))
                            ->getOptionLabelUsing(fn ($value) => $this->driverLabel(User::query()->with('driverProfile')->find($value))),
                    ])
                    ->action(function (Order $o, array $data) {
                        $driver = User::query()->with('driverProfile')->find($data['driver_id'] ?? null);
                        if (! $driver) {
                            return;
                        }
                        try {
                            app(OrderAssignmentService::class)->assign($o->id, $driver, auth()->user());
                        } catch (ApiException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }
                        Notification::make()
                            ->title(__('admin.assign.done', ['id' => $o->id, 'name' => $driver->name ?: $driver->phone]))
                            ->success()
                            ->send();
                    }),
            ])
            ->emptyStateHeading(__('admin.assign.empty'));
    }

    /** @return array<int, string> */
    private function driverOptions(Order $order, string $search = ''): array
    {
        return app(OrderAssignmentService::class)
            ->eligibleDrivers($order, $search)
            ->get()
            ->mapWithKeys(fn (User $u) => [$u->id => $this->driverLabel($u)])
            ->all();
    }

    private function driverLabel(?User $u): string
    {
        if (! $u) {
            return '';
        }
        $state = $u->driverProfile?->is_online ? __('admin.assign.online') : __('admin.assign.offline');
        $busy = DriverQueue::active((int) $u->id)->count();

        return trim(($u->name ?: '—').' · '.$u->phone.' · '.$state
            .($busy > 0 ? ' · '.__('admin.assign.in_hand', ['n' => $busy]) : ''));
    }
}
