<?php

namespace App\Filament\Resources;

use App\Data\Models\SupportTicket;
use App\Filament\Concerns\HasTranslatedNavigation;

use App\Filament\Resources\SupportTicketResource\Pages;
use App\Filament\Support\UploadPreview;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class SupportTicketResource extends Resource
{
    use HasTranslatedNavigation;

    protected static function translationKey(): string
    {
        return 'support_tickets';
    }

    protected static function singularTranslationKey(): string
    {
        return 'support_ticket';
    }

    protected static function navigationGroupKey(): string
    {
        return 'operations';
    }

    protected static ?string $model = SupportTicket::class;

    protected static ?string $navigationIcon = 'heroicon-o-lifebuoy';


    protected static ?int $navigationSort = 3;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('id')
                ->disabled()
                ->rushHelp('Ticket ID.', 'معرّف التذكرة.'),
            Forms\Components\Select::make('user_id')
                ->relationship('user', 'name')
                ->searchable()
                ->preload()
                ->disabled()
                ->rushHelp('User who opened the ticket.', 'المستخدم الذي فتح التذكرة.'),
            Forms\Components\TextInput::make('order_id')
                ->disabled()
                ->rushHelp('Related order ID if any.', 'معرّف الطلب المرتبط إن وُجد.'),
            Forms\Components\TextInput::make('issue_type')
                ->disabled()
                ->rushHelp('Category of the issue from the app.', 'تصنيف المشكلة من التطبيق.'),
            Forms\Components\TextInput::make('subject')
                ->disabled()
                ->rushHelp('Short subject line.', 'عنوان مختصر.'),
            Forms\Components\Textarea::make('description')
                ->rows(4)
                ->disabled()
                ->columnSpanFull()
                ->rushHelp('Full description written by the user.', 'الوصف الكامل الذي كتبه المستخدم.'),
            Forms\Components\Select::make('status')
                ->options([
                    SupportTicket::STATUS_OPEN => __('admin.values.open'),
                    SupportTicket::STATUS_IN_PROGRESS => __('admin.values.in_progress'),
                    SupportTicket::STATUS_RESOLVED => __('admin.values.resolved'),
                    SupportTicket::STATUS_CLOSED => __('admin.values.closed'),
                ])
                ->required()
                ->rushHelp(
                    'Admin workflow status for this ticket.',
                    'حالة متابعة الأدمن لهذه التذكرة.'
                ),
            Forms\Components\Textarea::make('admin_note')
                ->rows(3)
                ->columnSpanFull()
                ->rushHelp('Internal admin notes / reply context.', 'ملاحظات الأدمن الداخلية / سياق الرد.'),
            Forms\Components\Placeholder::make('attachment_preview')
                ->label(__('admin.fields.attachment'))
                ->columnSpanFull()
                ->content(fn (?SupportTicket $record) => UploadPreview::html($record?->attachment_path, __('admin.fields.attachment'), __('admin.no_file'))),
            Forms\Components\DateTimePicker::make('resolved_at')
                ->rushHelp('When the ticket was resolved/closed.', 'متى تم حل أو إغلاق التذكرة.'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')->label(__('admin.fields.id'))->limit(12)->copyable()->searchable(),
                Tables\Columns\TextColumn::make('user.name')->label(__('admin.fields.user'))->searchable(),
                Tables\Columns\TextColumn::make('order_id')->label(__('admin.fields.order_id'))->limit(12)->toggleable(),
                Tables\Columns\TextColumn::make('issue_type')->label(__('admin.fields.issue_type'))->badge(),
                Tables\Columns\TextColumn::make('subject')->label(__('admin.fields.subject'))->limit(40)->searchable(),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('admin.fields.status'))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        SupportTicket::STATUS_OPEN => 'warning',
                        SupportTicket::STATUS_IN_PROGRESS => 'info',
                        SupportTicket::STATUS_RESOLVED => 'success',
                        SupportTicket::STATUS_CLOSED => 'gray',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('admin_note')->label(__('admin.fields.admin_note'))->limit(30)->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('created_at')->label(__('admin.fields.created_at'))->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('resolved_at')->label(__('admin.fields.resolved_at'))->dateTime()->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('admin.fields.status'))
                    ->options([
                        SupportTicket::STATUS_OPEN => __('admin.values.open'),
                        SupportTicket::STATUS_IN_PROGRESS => __('admin.values.in_progress'),
                        SupportTicket::STATUS_RESOLVED => __('admin.values.resolved'),
                        SupportTicket::STATUS_CLOSED => __('admin.values.closed'),
                    ]),
                Tables\Filters\SelectFilter::make('issue_type')
                    ->label(__('admin.fields.issue_type')),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->mutateFormDataUsing(function (array $data): array {
                        if (in_array($data['status'] ?? null, [SupportTicket::STATUS_RESOLVED, SupportTicket::STATUS_CLOSED], true)
                            && empty($data['resolved_at'])) {
                            $data['resolved_at'] = now();
                        }

                        return $data;
                    }),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageSupportTickets::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
