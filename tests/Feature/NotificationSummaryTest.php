<?php

namespace Tests\Feature;

use App\Enums\Department;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The numbers behind the browser tab's "(N) …" and favicon dot
 * (resources/js/lib/tab-notifier.js).
 */
class NotificationSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_counts_unread_chat_new_orders_and_orders_ready_in_the_kitchen(): void
    {
        $cashier = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $friend = User::factory()->create(['role' => UserRole::Staff, 'is_active' => true]);

        $conversation = Conversation::create(['user_one_id' => min($cashier->id, $friend->id), 'user_two_id' => max($cashier->id, $friend->id)]);
        Message::create(['conversation_id' => $conversation->id, 'sender_id' => $friend->id, 'body' => 'Hi']);
        Message::create(['conversation_id' => $conversation->id, 'sender_id' => $friend->id, 'body' => 'Table 4?']);
        Message::create(['conversation_id' => $conversation->id, 'sender_id' => $cashier->id, 'body' => 'Mine — not unread for me']);

        foreach ([OrderStatus::Pending, OrderStatus::Pending, OrderStatus::Ready, OrderStatus::Preparing, OrderStatus::Served] as $i => $status) {
            Order::create(['order_number' => "88-N-{$i}", 'order_type' => 'takeout', 'status' => $status, 'payment_status' => PaymentStatus::Unpaid, 'total_amount' => '100.00']);
        }

        $this->actingAs($cashier)->getJson(route('notifications.summary'))
            ->assertOk()
            ->assertJson([
                'user_id' => $cashier->id,
                'restaurant' => true,
                'counts' => ['chat' => 2, 'orders' => 2, 'kitchen' => 1],
                'links' => ['chat' => route('chat.index'), 'orders' => route('orders.index'), 'kitchen' => route('kitchen.index')],
            ]);
    }

    public function test_a_massage_account_only_counts_its_chat(): void
    {
        $therapist = User::factory()->create(['role' => UserRole::Staff, 'department' => Department::Services, 'is_active' => true]);
        Order::create(['order_number' => '88-N-X', 'order_type' => 'takeout', 'status' => OrderStatus::Pending, 'payment_status' => PaymentStatus::Unpaid, 'total_amount' => '100.00']);

        $this->actingAs($therapist)->getJson(route('notifications.summary'))
            ->assertOk()
            ->assertJson(['restaurant' => false, 'counts' => ['chat' => 0, 'orders' => 0, 'kitchen' => 0]]);
    }

    public function test_signed_out_gets_nothing(): void
    {
        $this->getJson(route('notifications.summary'))->assertUnauthorized();
    }
}
