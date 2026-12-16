<?php

namespace App\Filament\Resources\PaymentResource\Pages;

use App\Data\Models\Payment;
use App\Filament\Resources\PaymentResource;
use App\Filament\Support\AutoLabel;
use App\Filament\Support\CsvExport;
use Filament\Resources\Pages\ManageRecords;

class ManagePayments extends ManageRecords
{
    protected static string $resource = PaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            CsvExport::action('payments', fn () => $this->getFilteredTableQuery()->with('user'), [
                __('admin.fields.order_id') => fn (Payment $p) => $p->order_id,
                __('admin.fields.customer') => fn (Payment $p) => $p->user?->name,
                __('admin.fields.method') => fn (Payment $p) => AutoLabel::value((string) $p->method),
                __('admin.fields.status') => fn (Payment $p) => AutoLabel::value((string) $p->status),
                __('admin.fields.amount') => fn (Payment $p) => $p->amount,
                __('admin.fields.refunded_amount') => fn (Payment $p) => $p->refunded_amount,
                __('admin.fields.paid_at') => fn (Payment $p) => $p->paid_at?->timezone('Asia/Dubai')->format('Y-m-d H:i'),
                __('admin.fields.stripe_payment_intent_id') => fn (Payment $p) => $p->stripe_payment_intent_id,
            ]),
        ];
    }
}
