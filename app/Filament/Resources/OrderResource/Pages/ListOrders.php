<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Data\Models\Order;
use App\Filament\Resources\OrderResource;
use App\Filament\Support\AutoLabel;
use App\Filament\Support\CsvExport;
use Filament\Resources\Pages\ListRecords;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CsvExport::action('orders', fn () => $this->getFilteredTableQuery()->with(['user', 'driver', 'service', 'status']), [
                __('admin.fields.id') => fn (Order $o) => $o->id,
                __('admin.fields.ordered_at') => fn (Order $o) => $o->ordered_at?->timezone('Asia/Dubai')->format('Y-m-d H:i'),
                __('admin.fields.status') => fn (Order $o) => AutoLabel::value((string) ($o->status?->code ?? $o->status_id)),
                __('admin.fields.service') => fn (Order $o) => AutoLabel::value((string) $o->service?->service_name),
                __('admin.fields.customer') => fn (Order $o) => $o->user?->name,
                __('admin.fields.driver') => fn (Order $o) => $o->driver?->name,
                __('admin.fields.payment_method') => fn (Order $o) => AutoLabel::value((string) $o->payment_method),
                __('admin.fields.total') => fn (Order $o) => $o->total,
                __('admin.fields.app_commission') => fn (Order $o) => $o->app_commission,
                __('admin.fields.rush_fee') => fn (Order $o) => $o->rush_fee,
                __('admin.fields.driver_earning_amount') => fn (Order $o) => $o->driver_earning_amount,
                __('admin.fields.tip_amount') => fn (Order $o) => $o->tip_amount,
                __('admin.fields.discount_amount') => fn (Order $o) => $o->discount_amount,
            ]),
        ];
    }
}
