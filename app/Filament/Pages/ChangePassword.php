<?php

namespace App\Filament\Pages;

use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ChangePassword extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-key';

    protected static bool $shouldRegisterNavigation = false;

    protected static string $view = 'filament.pages.change-password';

    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('admin.nav.change_password');
    }

    public function getTitle(): string | \Illuminate\Contracts\Support\Htmlable
    {
        return __('admin.nav.change_password');
    }

    public function getHeading(): string | \Illuminate\Contracts\Support\Htmlable
    {
        return __('admin.nav.change_password');
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make(__('admin.sections.change_password'))
                    ->description(__('admin.sections.change_password_help'))
                    ->schema([
                        Forms\Components\TextInput::make('current_password')
                            ->label(__('admin.fields.current_password'))
                            ->password()
                            ->revealable()
                            ->required()
                            ->autocomplete('current-password')
                            ->validationAttribute(__('admin.fields.current_password'))
                            ->rushHelp(
                                'Your current dashboard login password.',
                                'كلمة مرور تسجيل الدخول الحالية للوحة التحكم.'
                            ),
                        Forms\Components\TextInput::make('password')
                            ->label(__('admin.fields.new_password'))
                            ->password()
                            ->revealable()
                            ->required()
                            ->minLength(8)
                            ->autocomplete('new-password')
                            ->validationAttribute(__('admin.fields.new_password'))
                            ->rushHelp(
                                'Choose a new password (at least 8 characters).',
                                'اختر كلمة مرور جديدة (8 أحرف على الأقل).'
                            ),
                        Forms\Components\TextInput::make('password_confirmation')
                            ->label(__('admin.fields.confirm_password'))
                            ->password()
                            ->revealable()
                            ->required()
                            ->same('password')
                            ->autocomplete('new-password')
                            ->validationAttribute(__('admin.fields.confirm_password'))
                            ->rushHelp(
                                'Re-type the new password to confirm.',
                                'أعد كتابة كلمة المرور الجديدة للتأكيد.'
                            ),
                    ])
                    ->columns(1),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $user = auth()->user();

        if (! $user || ! Hash::check((string) $data['current_password'], (string) $user->password)) {
            throw ValidationException::withMessages([
                'data.current_password' => [__('validation.current_password')],
            ]);
        }

        $user->forceFill([
            'password' => $data['password'],
        ])->save();

        $this->form->fill();

        Notification::make()
            ->title(__('admin.password_changed'))
            ->success()
            ->send();
    }
}
