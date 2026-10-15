<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\SplitBill;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Split bill on the order page (App\Services\SplitBill): divide an unpaid
 * slip into two to five bills by item, or undo it while none is paid.
 */
class SplitBillController extends Controller
{
    public function store(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate([
            'bills' => ['required', 'integer', 'min:2', 'max:'.SplitBill::MAX_BILLS],
            'assign' => ['required', 'array'],
            'assign.*' => ['array'],
            'assign.*.*' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $bills = SplitBill::split($order, (int) $data['bills'], $data['assign'], $request->user());

        return redirect()->route('orders.show', $order)
            ->with('status', __('Order :number is now :n bills — pay each one on its own.', ['number' => $order->orderNumber(), 'n' => count($bills)]));
    }

    public function destroy(Request $request, Order $order): RedirectResponse
    {
        $root = SplitBill::undo($order, $request->user());

        return redirect()->route('orders.show', $root)
            ->with('status', __('The split was undone — :number is one bill again.', ['number' => $root->orderNumber()]));
    }
}
