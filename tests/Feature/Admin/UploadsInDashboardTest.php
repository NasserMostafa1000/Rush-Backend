<?php

namespace Tests\Feature\Admin;

use App\Business\Services\FileStorageService;
use App\Data\Models\Order;
use App\Data\Models\OrderDetail;
use App\Data\Models\OrderStatus;
use App\Data\Models\SupportTicket;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\Resources\OrderResource\RelationManagers\DetailsRelationManager;
use App\Filament\Resources\SupportTicketResource\Pages\ManageSupportTickets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class UploadsInDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['services.media.fake' => false, 'services.media.disk' => 'public']);
    }

    private function admin(): User
    {
        return User::factory()->create(['user_role_id' => UserRole::ADMIN]);
    }

    public function test_support_attachment_is_stored_and_shown(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->post('/api/v1/support/tickets', [
            'issue_type' => 'payment',
            'subject' => 'Charged twice',
            'description' => 'Details of the problem',
            'attachment' => UploadedFile::fake()->create('proof.jpg', 100, 'image/jpeg'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $ticket = SupportTicket::query()->firstOrFail();
        Storage::disk('public')->assertExists($ticket->attachment_path);

        $this->actingAs($this->admin());
        Livewire::test(ManageSupportTickets::class)
            ->mountTableAction('edit', $ticket)
            ->assertSeeHtml(basename($ticket->attachment_path).'"');
    }

    public function test_order_invoice_is_shown_in_order_details(): void
    {
        $path = app(FileStorageService::class)->upload(UploadedFile::fake()->create('invoice.jpg', 100, 'image/jpeg'), 'invoices');
        $order = Order::query()->create([
            'id' => 'RSH-INV001',
            'user_id' => User::factory()->create()->id,
            'service_id' => 3,
            'status_id' => OrderStatus::AWAITING_DRIVER,
            'total' => 10,
            'subtotal' => 10,
            'ordered_at' => now('UTC'),
        ]);
        OrderDetail::query()->forceCreate([
            'id' => 'RSH-DET001',
            'order_id' => $order->id,
            'transportation_id' => 1,
            'delivery_speed_id' => 1,
            'pickup_latitude' => 25.1,
            'pickup_longitude' => 55.2,
            'dropoff_latitude' => 25.2,
            'dropoff_longitude' => 55.3,
            'sender_name' => 'S',
            'sender_phone' => '1',
            'receiver_name' => 'R',
            'receiver_phone' => '2',
            'invoice_image_path' => $path,
        ]);

        $this->actingAs($this->admin());
        Livewire::test(DetailsRelationManager::class, ['ownerRecord' => $order, 'pageClass' => ViewOrder::class])
            ->assertSuccessful()
            ->assertSee(basename($path));
    }

    public function test_stored_extension_comes_from_content_not_from_the_client(): void
    {
        $file = UploadedFile::fake()->create('page.html', 10, 'image/jpeg');

        $this->assertStringEndsWith('.jpg', app(FileStorageService::class)->upload($file, 'support'));
    }
}
