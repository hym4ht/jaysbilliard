<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\FnbOrder;
use App\Models\Menu;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PakasirWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_pakasir_webhook_marks_fnb_order_as_paid_and_reduces_stock(): void
    {
        $user = $this->createUser();
        $menu = Menu::create([
            'name' => 'Kopi Susu',
            'category' => 'Minuman',
            'price' => 15000,
            'stock' => 10,
            'status' => 'available',
        ]);

        $order = FnbOrder::create([
            'user_id' => $user->id,
            'midtrans_order_id' => 'FNB-test-pakasir-123',
            'subtotal' => 15000,
            'tax' => 1500,
            'total' => 16500,
            'status' => 'pending',
            'items' => [
                ['menu_id' => $menu->id, 'name' => 'Kopi Susu', 'quantity' => 2, 'price' => 15000],
            ],
        ]);

        $payload = [
            'amount' => 16500,
            'order_id' => 'FNB-test-pakasir-123',
            'project' => 'jays-billiard',
            'status' => 'completed',
            'payment_method' => 'qris',
            'completed_at' => now()->toIso8601String(),
        ];

        $response = $this->postJson('/api/webhook/pakasir', $payload);

        $response->assertOk()
            ->assertJsonPath('message', 'Webhook processed successfully');

        $this->assertDatabaseHas('fnb_orders', [
            'id' => $order->id,
            'status' => 'paid',
            'payment_method' => 'qris',
        ]);

        $this->assertNotNull($order->fresh()->paid_at);
        $this->assertEquals(8, $menu->fresh()->stock);
    }

    public function test_pakasir_webhook_marks_booking_as_booked(): void
    {
        $user = $this->createUser();
        $table = Table::create([
            'name' => 'Meja 1',
            'type' => 'regular',
            'price_per_hour' => 50000,
            'is_available' => true,
        ]);

        $booking = Booking::create([
            'user_id' => $user->id,
            'table_id' => $table->id,
            'customer_name' => $user->name,
            'phone' => $user->phone,
            'booking_date' => now()->addDay()->toDateString(),
            'start_time' => '14:00:00',
            'end_time' => '16:00:00',
            'total_price' => 100000,
            'status' => 'pending',
            'payment_method' => 'qris',
        ]);

        $payload = [
            'amount' => 100000,
            'order_id' => 'ORDER-' . $booking->id . '-xyz',
            'status' => 'completed',
            'payment_method' => 'qris',
            'completed_at' => now()->toIso8601String(),
        ];

        $response = $this->postJson('/api/webhook/pakasir', $payload);

        $response->assertOk()
            ->assertJsonPath('message', 'Webhook processed successfully');

        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'booked',
        ]);
    }

    public function test_pakasir_webhook_rejects_missing_payload_fields(): void
    {
        $response = $this->postJson('/api/webhook/pakasir', []);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Invalid webhook payload');
    }

    private function createUser(): User
    {
        return User::create([
            'name' => 'Budi',
            'username' => 'budi',
            'email' => 'budi@example.com',
            'phone' => '08123456789',
            'password' => Hash::make('password'),
            'role' => 'user',
        ]);
    }
}
