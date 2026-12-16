<?php

namespace Tests\Feature\Admin;

use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_page_renders_in_both_languages(): void
    {
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $this->actingAs($admin, 'web')->withSession(['admin_locale' => 'ar'])
            ->get('/admin/reports')->assertOk()->assertSee('التقارير')->assertSee('الأرباح حسب الخدمة والمركبة');
        $this->actingAs($admin, 'web')->withSession(['admin_locale' => 'en'])
            ->get('/admin/reports')->assertOk()->assertSee('Profit by service and vehicle');
    }

    public function test_orders_and_payments_export_to_csv(): void
    {
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $this->actingAs($admin, 'web');
        \Livewire\Livewire::test(\App\Filament\Resources\OrderResource\Pages\ListOrders::class)
            ->callAction('exportCsv')->assertFileDownloaded();
        \Livewire\Livewire::test(\App\Filament\Resources\PaymentResource\Pages\ManagePayments::class)
            ->callAction('exportCsv')->assertFileDownloaded();
    }
}
