<?php

namespace App\Filament\Resources\DriverResource\Schemas;

use App\Data\Models\DriverProfile;
use App\Data\Models\User;
use App\Filament\Support\UserResourceSchema;
use Filament\Forms;
use Filament\Forms\Form;

final class DriverFormSchema
{
    public static function configure(Form $form): Form
    {
        return $form->schema([
            ...UserResourceSchema::formSchema(includeRole: false),
            Forms\Components\Section::make(__('admin.sections.driver_profile'))
                ->relationship('driverProfile')
                ->schema([
                    Forms\Components\Select::make('verification_status')
                        ->options([
                            DriverProfile::STATUS_INCOMPLETE => __('admin.driver_status.incomplete'),
                            DriverProfile::STATUS_UNDER_REVIEW => __('admin.driver_status.under_review'),
                            DriverProfile::STATUS_APPROVED => __('admin.driver_status.approved'),
                            DriverProfile::STATUS_REJECTED => __('admin.driver_status.rejected'),
                            DriverProfile::STATUS_CHANGES_REQUESTED => __('admin.driver_status.changes_requested'),
                        ])
                        ->required()
                        ->rushHelp(
                            'Admin verification status. Only approved drivers can go online and receive offers.',
                            'حالة التحقق. السائق المعتمد فقط يمكنه الأونلاين واستقبال العروض.'
                        ),
                    Forms\Components\Textarea::make('verification_note')
                        ->rows(2)
                        ->columnSpanFull()
                        ->rushHelp(
                            'Internal note for approve/reject decisions.',
                            'ملاحظة داخلية لقرار القبول أو الرفض.'
                        ),
                    Forms\Components\TextInput::make('national_id_number')
                        ->rushHelp('Emirates ID / national ID number.', 'رقم الهوية الوطنية / الإماراتية.'),
                    Forms\Components\TextInput::make('service_area')
                        ->rushHelp('City/area the driver covers.', 'المدينة أو المنطقة التي يغطيها السائق.'),
                    Forms\Components\TextInput::make('emergency_contact_name')
                        ->rushHelp('Emergency contact full name.', 'اسم جهة اتصال الطوارئ.'),
                    Forms\Components\TextInput::make('emergency_contact_phone')
                        ->rushHelp('Emergency contact phone.', 'هاتف جهة اتصال الطوارئ.'),
                    Forms\Components\TextInput::make('bank_name')
                        ->rushHelp('Bank name for payouts.', 'اسم البنك للتحويلات.'),
                    Forms\Components\TextInput::make('iban')
                        ->rushHelp('IBAN for driver payouts.', 'الآيبان لتحويل أرباح السائق.'),
                    Forms\Components\TextInput::make('ziina_payment_link')
                        ->columnSpanFull()
                        ->rushHelp('Optional Ziina payment link for payouts.', 'رابط زيينة اختياري للمدفوعات.'),
                    Forms\Components\Toggle::make('is_online')
                        ->rushHelp(
                            'Whether the driver is currently online and can receive orders.',
                            'هل السائق أونلاين حاليًا ويمكنه استقبال الطلبات.'
                        ),
                    Forms\Components\DateTimePicker::make('submitted_at')
                        ->rushHelp('When the driver submitted documents for review.', 'متى أرسل السائق مستنداته للمراجعة.'),
                    Forms\Components\DateTimePicker::make('verified_at')
                        ->rushHelp('When the driver was approved.', 'متى تم اعتماد السائق.'),
                    Forms\Components\TextInput::make('last_latitude')->hidden()
                        ->numeric()
                        ->rushHelp('Last GPS latitude from the driver app.', 'آخر خط عرض من تطبيق السائق.'),
                    Forms\Components\TextInput::make('last_longitude')->hidden()
                        ->numeric()
                        ->rushHelp('Last GPS longitude from the driver app.', 'آخر خط طول من تطبيق السائق.'),
                    Forms\Components\DateTimePicker::make('last_online_at')
                        ->rushHelp('Last time the driver was marked online.', 'آخر مرة كان السائق أونلاين.'),
                ])
                ->columns(2),
            Forms\Components\Section::make(__('admin.sections.driver_documents'))
                ->description(__('admin.sections.driver_documents_help'))
                ->schema([
                    Forms\Components\ViewField::make('documents_gallery')
                        ->label('')
                        ->view('filament.resources.drivers.documents-gallery')
                        ->viewData(fn (Forms\Components\ViewField $component): array => [
                            'record' => $component->getRecord(),
                        ])
                        ->columnSpanFull()
                        ->visible(fn (?User $record): bool => $record !== null),
                ]),
        ]);
    }
}
