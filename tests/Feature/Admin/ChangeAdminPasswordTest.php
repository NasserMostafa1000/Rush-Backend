<?php

namespace Tests\Feature\Admin;

use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class ChangeAdminPasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_change_dashboard_password(): void
    {
        $admin = User::factory()->create([
            'user_role_id' => UserRole::ADMIN,
            'email' => 'admin@rush.local',
            'password' => Hash::make('password'),
        ]);

        $this->actingAs($admin);

        Livewire::test(\App\Filament\Pages\ChangePassword::class)
            ->fillForm([
                'current_password' => 'password',
                'password' => 'new-admin-1',
                'password_confirmation' => 'new-admin-1',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue(Hash::check('new-admin-1', (string) $admin->fresh()->password));
    }

    public function test_wrong_current_password_is_rejected(): void
    {
        $admin = User::factory()->create([
            'user_role_id' => UserRole::ADMIN,
            'password' => Hash::make('password'),
        ]);

        $this->actingAs($admin);

        Livewire::test(\App\Filament\Pages\ChangePassword::class)
            ->fillForm([
                'current_password' => 'wrong-pass',
                'password' => 'new-admin-1',
                'password_confirmation' => 'new-admin-1',
            ])
            ->call('save')
            ->assertHasFormErrors(['current_password']);

        $this->assertTrue(Hash::check('password', (string) $admin->fresh()->password));
    }
}
