<?php

namespace App\Services;

use App\Enums\InvoiceSnapshotStatus;
use App\Enums\PaymentStatus;
use App\Events\KitchenUpdated;
use App\Events\OrderUpdated;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Split bill: one order slip paid as two to five bills, each with its own
 * discounts, payments and receipt.
 *
 * The slip itself becomes Bill 1; Bills 2–5 are orders of their own on the
 * same table and tab, numbered "<slip no.>-B2"…, pointing back to it through
 * split_parent_id. Lines are moved to the bill they're assigned to; a line
 * can be divided by quantity (3 of the 5 beers here, 2 there) unless it is
 * weighed, carries add-ons or has cancelled quantity — those move whole.
 * Nothing about a bill is special afterwards: checkout, discounts, receipts,
 * voids and Reports treat it like any slip.
 */
class SplitBill
{
    public const MAX_BILLS = 5;

    /**
     * Whether the slip can still be split (or have its split undone).
     */
    public static function canSplit(Order $order): bool
    {
        return ! $order->isSplit()
            && $order->merged_into_order_id === null
            && ! $order->status->isFinal()
            && self::unpaid($order)
            && $order->items->contains(fn (OrderItem $item) => ! $item->isFullyCancelled());
    }

    public static function canUndo(Order $order): bool
    {
        return $order->isSplit() && $order->allBills()->every(fn (Order $bill) => self::unpaid($bill) && ! $bill->status->isFinal());
    }

    /**
     * A line moves whole (no dividing its quantity) when it is weighed, has
     * add-ons, or has cancelled quantity.
     */
    public static function movesWhole(OrderItem $item): bool
    {
        return $item->isWeighed()
            || $item->addOnLines->isNotEmpty()
            || $item->cancelledQuantity() > 0;
    }

    /**
     * @param  array<int|string, array<int|string, int|string>>  $assignments  item id => [bill no. => quantity]
     * @return list<Order> the bills, Bill 1 first
     */
    public static function split(Order $order, int $bills, array $assignments, User $actor): array
    {
        $order->load(['items.adjustments', 'items.addOnLines']);

        if (! self::canSplit($order)) {
            throw ValidationException::withMessages(['split' => __('This slip can no longer be split (it is paid, closed or already split).')]);
        }
        if ($bills < 2 || $bills > self::MAX_BILLS) {
            throw ValidationException::withMessages(['split' => __('Split into 2 to :max bills.', ['max' => self::MAX_BILLS])]);
        }

        // Plan: item id => [bill => qty], validated against each line.
        $plan = [];
        $billHasItems = array_fill(1, $bills, false);
        foreach ($order->items->whereNull('parent_order_item_id') as $item) {
            $wanted = collect($assignments[$item->id] ?? [])
                ->map(fn ($qty) => (int) $qty)
                ->filter(fn (int $qty, $bill) => $qty > 0 && (int) $bill >= 1 && (int) $bill <= $bills)
                ->mapWithKeys(fn (int $qty, $bill) => [(int) $bill => $qty]);

            // Fully cancelled lines simply stay on Bill 1.
            if ($item->isFullyCancelled()) {
                $plan[$item->id] = [1 => $item->quantity];

                continue;
            }

            $needed = $item->isWeighed() ? 1 : $item->activeQuantity();
            if ($wanted->isEmpty()) {
                $wanted = collect([1 => $needed]);
            }

            if ($wanted->sum() !== $needed) {
                throw ValidationException::withMessages(['split' => __(':item: :assigned of :qty assigned — every one must go to a bill.', ['item' => $item->item_name, 'assigned' => $wanted->sum(), 'qty' => $needed])]);
            }
            if (self::movesWhole($item) && $wanted->count() > 1) {
                throw ValidationException::withMessages(['split' => __(':item can only go to one bill as a whole.', ['item' => $item->item_name])]);
            }

            $plan[$item->id] = $wanted->all();
            foreach (array_keys($plan[$item->id]) as $bill) {
                $billHasItems[$bill] = true;
            }
        }

        foreach ($billHasItems as $bill => $has) {
            if (! $has) {
                throw ValidationException::withMessages(['split' => __('Bill :n has nothing on it — give every bill at least one item.', ['n' => $bill])]);
            }
        }

        $result = DB::transaction(function () use ($order, $bills, $plan, $actor) {
            $order->update(['bill_number' => 1]);
            $billOrders = [1 => $order];

            for ($n = 2; $n <= $bills; $n++) {
                $billOrders[$n] = Order::create([
                    'order_number' => self::billNumberFor($order, $n),
                    'order_type' => $order->order_type,
                    'area_id' => $order->area_id,
                    'space_category_id' => $order->space_category_id,
                    'space_id' => $order->space_id,
                    'space_session_id' => $order->space_session_id,
                    'guest_session_id' => $order->guest_session_id,
                    'created_by' => $order->created_by,
                    'order_source' => $order->order_source,
                    'status' => $order->status,
                    'payment_status' => PaymentStatus::Unpaid,
                    'customer_name' => $order->customer_name,
                    'total_amount' => '0.00',
                    'split_parent_id' => $order->id,
                    'bill_number' => $n,
                ]);
            }

            foreach ($order->items->whereNull('parent_order_item_id') as $item) {
                $parts = $plan[$item->id];
                ksort($parts);
                $first = true;
                foreach ($parts as $bill => $qty) {
                    if ($first) {
                        // The original line stays as the first part.
                        $first = false;
                        $updates = ['order_id' => $billOrders[$bill]->id];
                        if (count($parts) > 1) {
                            $updates += ['quantity' => $qty, 'subtotal' => bcmul((string) $item->unit_price, (string) $qty, 2)];
                        }
                        $item->update($updates);
                        $item->addOnLines()->update(['order_id' => $billOrders[$bill]->id]);

                        continue;
                    }

                    $copy = $item->replicate();
                    $copy->order_id = $billOrders[$bill]->id;
                    $copy->quantity = $qty;
                    $copy->subtotal = bcmul((string) $item->unit_price, (string) $qty, 2);
                    $copy->save();
                }
            }

            foreach ($billOrders as $billOrder) {
                $billOrder->unsetRelation('items');
                $billOrder->recalculateTotal();
            }

            activity()->causedBy($actor)->performedOn($order)
                ->log(__('Order :number split into :n bills.', ['number' => $order->orderNumber(), 'n' => $bills]));

            return array_values($billOrders);
        });

        self::announce($order);

        return $result;
    }

    /**
     * Put every bill's lines back on the slip and retire Bills 2–5 — only
     * while none of them has been paid.
     */
    public static function undo(Order $order, User $actor): Order
    {
        $root = $order->billRoot();

        if (! self::canUndo($root)) {
            throw ValidationException::withMessages(['split' => __('The split can only be undone while no bill has been paid.')]);
        }

        DB::transaction(function () use ($root, $actor) {
            // Bills 2–5 are kept as empty shells marked merged back into the
            // slip — the same way a merged slip is retired — so nothing that
            // already points at them (a printed kitchen slip) is lost, and
            // Reports never count them (ReportController::countableOrders).
            foreach ($root->splitBills()->get() as $bill) {
                OrderItem::where('order_id', $bill->id)->update(['order_id' => $root->id]);
                $bill->update([
                    'split_parent_id' => null,
                    'bill_number' => null,
                    'merged_into_order_id' => $root->id,
                    'status' => \App\Enums\OrderStatus::Completed,
                    'total_amount' => '0.00',
                    'notes' => trim((string) $bill->notes.' '.__('Split undone — merged back into :number', ['number' => $root->orderNumber()])),
                ]);
            }

            $root->update(['bill_number' => null]);
            self::rejoinDividedLines($root);
            $root->unsetRelation('items');
            $root->recalculateTotal();

            activity()->causedBy($actor)->performedOn($root)
                ->log(__('Split of order :number undone.', ['number' => $root->orderNumber()]));
        });

        self::announce($root);

        return $root->fresh();
    }

    /**
     * After an undo, a line that the split divided (3 beers here, 2 there)
     * becomes one line again: plain lines of the same item, price, note and
     * kitchen round are added back together.
     */
    protected static function rejoinDividedLines(Order $root): void
    {
        $lines = OrderItem::with(['adjustments', 'addOnLines'])
            ->where('order_id', $root->id)
            ->whereNull('parent_order_item_id')
            ->orderBy('id')
            ->get()
            ->reject(fn (OrderItem $item) => self::movesWhole($item));

        $lines->groupBy(fn (OrderItem $item) => implode('|', [
            $item->menu_item_id, $item->menu_item_variant_id, $item->item_name, $item->unit_price,
            $item->notes, $item->batch_number, $item->confirmation_status?->value, $item->quotation_id,
        ]))->each(function ($same) {
            if ($same->count() < 2) {
                return;
            }
            $keep = $same->first();
            $quantity = (int) $same->sum('quantity');
            $keep->update(['quantity' => $quantity, 'subtotal' => bcmul((string) $keep->unit_price, (string) $quantity, 2)]);
            $same->slice(1)->each(fn (OrderItem $item) => $item->delete());
        });
    }

    /**
     * "88-1015-004-B2"; a slip split again after an undo gets "-B2-2" so
     * every order number stays unique.
     */
    protected static function billNumberFor(Order $order, int $n): string
    {
        $base = $order->order_number.'-B'.$n;
        $candidate = $base;
        $try = 1;
        while (Order::where('order_number', $candidate)->exists()) {
            $candidate = $base.'-'.(++$try);
        }

        return $candidate;
    }

    protected static function unpaid(Order $order): bool
    {
        return $order->payment_status !== PaymentStatus::Paid
            && ! $order->invoiceSnapshots()->where('status', InvoiceSnapshotStatus::Active)->exists()
            && ! $order->payments()->where('status', \App\Enums\OrderPaymentStatus::Recorded)->exists();
    }

    protected static function announce(Order $order): void
    {
        try {
            broadcast(new OrderUpdated($order->fresh(), 'items_added'));
            broadcast(new KitchenUpdated);
        } catch (\Throwable) {
            // The websocket being down never blocks a split.
        }
    }
}
