<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Message;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the browser tab shows as "(5) Order Management" plus a dot on the
 * favicon (resources/js/lib/tab-notifier.js): unread chat for everyone, and
 * for the restaurant's own accounts the new orders waiting (Pending — the
 * same count as the sidebar badge) and the orders the kitchen has Ready to
 * serve. Refetched whenever one of those changes over the websocket.
 */
class NotificationSummaryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        // Every POS has its own orders and kitchen now; the counts are this
        // one's (App\Support\CurrentDepartment).
        $restaurant = in_array($user->role, [UserRole::Superadmin, UserRole::Admin, UserRole::Staff], true);
        // Massage and Cosmetics have no Kitchen: no "ready to serve" count,
        // nothing links there.
        $hasKitchen = \App\Support\CurrentDepartment::orRestaurant()->hasKitchen();

        return response()->json([
            'user_id' => $user->id,
            'restaurant' => $restaurant,
            'counts' => [
                'chat' => Message::unreadCountForUser($user->id),
                'orders' => $restaurant ? Order::where('status', OrderStatus::Pending)->count() : 0,
                'kitchen' => $restaurant && $hasKitchen
                    ? Order::where('status', OrderStatus::Ready)->whereNull('merged_into_order_id')->count()
                    : 0,
            ],
            'links' => [
                'chat' => route('chat.index'),
                'orders' => route('orders.index'),
                'kitchen' => $hasKitchen ? route('kitchen.index') : route('orders.index'),
            ],
        ]);
    }
}
