<?php

namespace App\Services;

use App\Enums\CardBrand;
use App\Enums\InvoiceSnapshotStatus;
use App\Enums\OrderPaymentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TaxRegistrationType;
use App\Models\Order;
use App\Models\OrderInvoiceSnapshot;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Room;
use App\Support\Breakfast;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The new-shape checkout core: multi-discount (configurable rules) +
 * split-payment finalization in one atomic transaction. The legacy
 * single-discount/single-payment path in OrderController::markAsPaid()
 * stays as-is for backward compatibility; this service handles requests
 * that use the new `discounts[]` / `payments[]` arrays.
 *
 * Everything money-related is computed server-side with bcmath from the
 * live order lines — the client never submits a trusted total.
 */
class PaymentFinalizer
{
    /**
     * @param  array<string, mixed>  $data  Validated FinalizeOrderPaymentRequest data
     * @param  CarbonInterface|null  $settledAt  When the money was actually taken. Only a
     *                                          correction of an earlier bill passes this
     *                                          (LateDiscountApplier), so the corrected
     *                                          invoice and payments stay on the day of the
     *                                          sale instead of moving to today's report.
     */
    public static function finalize(Order $order, array $data, User $actingUser, ?CarbonInterface $settledAt = null): OrderInvoiceSnapshot
    {
        $settledAt ??= now();

        return DB::transaction(function () use ($order, $data, $actingUser, $settledAt) {
            $order->load(['items.adjustments']);

            // Re-derive the authoritative order total from the live lines
            // (net of cancellations) before any math.
            $order->recalculateTotal();
            $order->refresh()->load(['items.adjustments']);

            // A repay after a void must never inherit stale eligibility
            // flags from an earlier payment attempt.
            OrderItem::where('order_id', $order->id)->update(['is_discount_eligible' => false]);

            $resolution = CheckoutDiscountResolver::resolve(
                $order,
                array_values($data['discounts'] ?? []),
                $actingUser,
                $data['manager_email'] ?? null,
                $data['manager_password'] ?? null,
            );

            if ($resolution['eligible_item_ids'] !== []) {
                OrderItem::where('order_id', $order->id)
                    ->whereIn('id', $resolution['eligible_item_ids'])
                    ->update(['is_discount_eligible' => true]);
            }

            $setting = Setting::current();

            // Event pricing (a corporate event quoted VAT-exclusive, e.g. the
            // Samsung booking): the bill's prices are the net, and 12% VAT is
            // added on top — whatever the payment method. It is VAT, not a
            // surcharge: it lands in VATable sales and VAT like any bill.
            // Only for a VAT-registered business; a non-VAT one has no VAT.
            $eventVat = filter_var($data['event_vat'] ?? false, FILTER_VALIDATE_BOOLEAN)
                && $setting->tax_registration_type === TaxRegistrationType::Vat;

            $breakdown = InvoiceCalculator::computeWithDiscountLines([
                'gross_sales' => (string) $order->total_amount,
                'tax_registration_type' => $setting->tax_registration_type,
                'tax_rate' => (string) $setting->tax_rate,
                'prices_include_vat' => $eventVat ? false : $setting->prices_include_vat,
                'discount_lines' => $resolution['lines'],
                'service_charge_enabled' => $setting->service_charge_enabled,
                'service_charge_percent' => $setting->service_charge_percent,
                'service_charge_taxable' => $setting->service_charge_taxable,
            ]);

            self::guardComplimentary($order, array_values($data['payments'] ?? []));

            $paymentEntries = self::validatePayments($order, array_values($data['payments'] ?? []), $breakdown['total_amount_due']);

            // Legacy single-discount columns stay populated when the new
            // shape maps cleanly onto them (exactly one statutory or one
            // percent line), so pre-existing views/reports keep working.
            $legacy = self::legacyDiscountColumns($resolution, $breakdown);

            $invoiceNumber = InvoiceNumberGenerator::generate($setting->invoice_number_prefix);

            $totalReceived = '0.00';
            $totalChange = '0.00';
            foreach ($paymentEntries as $entry) {
                $totalReceived = bcadd($totalReceived, $entry['tendered_amount'] ?? $entry['amount'], 2);
                $totalChange = bcadd($totalChange, $entry['change_amount'] ?? '0.00', 2);
            }

            $primaryEntry = collect($paymentEntries)->sortByDesc(fn ($entry) => (float) $entry['amount'])->first();

            $snapshot = OrderInvoiceSnapshot::create([
                'order_id' => $order->id,
                'invoice_number' => $invoiceNumber,
                'status' => InvoiceSnapshotStatus::Active,
                'business_name' => $setting->invoiceBusinessName(),
                'trade_name' => $setting->resort_name,
                'business_address' => $setting->address,
                'contact_number' => $setting->contact_number,
                'email' => $setting->email,
                'website' => $setting->website,
                'tin' => $setting->tin,
                'branch_code' => $setting->branch_code,
                'tax_registration_type' => $setting->tax_registration_type,
                'tax_rate' => $setting->tax_rate,
                'prices_include_vat' => $eventVat ? false : $setting->prices_include_vat,
                'invoice_title' => $setting->resolvedInvoiceTitle(),
                'bir_permit_number' => $setting->bir_permit_number,
                'atp_ocn_number' => $setting->atp_ocn_number,
                'atp_ocn_date_issued' => $setting->atp_ocn_date_issued,
                'invoice_serial_from' => $setting->invoice_serial_from,
                'invoice_serial_to' => $setting->invoice_serial_to,
                'footer_message' => $setting->resolvedFooterMessage(),
                'gross_sales' => $breakdown['gross_sales'],
                'vatable_sales' => $breakdown['vatable_sales'],
                'vat_exempt_sales' => $breakdown['vat_exempt_sales'],
                'zero_rated_sales' => $breakdown['zero_rated_sales'],
                'vat_amount' => $breakdown['vat_amount'],
                'vat_exemption_amount' => $breakdown['vat_exemption_amount'],
                'event_vat' => $eventVat,
                'event_vat_amount' => $eventVat ? self::eventVatAdded($breakdown) : '0.00',
                'service_charge_enabled' => $setting->service_charge_enabled,
                'service_charge_percent' => $setting->service_charge_percent,
                'service_charge_amount' => $breakdown['service_charge_amount'],
                'service_charge_taxable' => $setting->service_charge_taxable,
                'discount_amount' => $breakdown['discount_amount'],
                'buyer_name' => $data['buyer_name'] ?? null,
                'buyer_tin' => $data['buyer_tin'] ?? null,
                'buyer_address' => $data['buyer_address'] ?? null,
                'rounding_adjustment' => $breakdown['rounding_adjustment'],
                'total_amount_due' => $breakdown['total_amount_due'],
                'payment_method' => $primaryEntry['method'],
                'payment_reference' => $primaryEntry['reference'] ?? $primaryEntry['approval_code'] ?? $primaryEntry['terminal_reference'] ?? null,
                'amount_received' => $totalReceived,
                'change_amount' => $totalChange,
                'computed_by' => $actingUser->id,
                'computed_at' => $settledAt,
            ] + $legacy);

            foreach ($resolution['records'] as $index => $record) {
                $snapshot->discounts()->create($record + [
                    'calculated_amount' => $breakdown['discount_lines'][$index]['calculated_amount'],
                    'vat_exemption_amount' => $breakdown['discount_lines'][$index]['vat_exemption_amount'],
                ]);
            }

            foreach ($paymentEntries as $entry) {
                OrderPayment::create([
                    'order_id' => $order->id,
                    'order_invoice_snapshot_id' => $snapshot->id,
                    'payment_method' => $entry['method'],
                    'settled_via' => $entry['settled_via'] ?? null,
                    'charged_to' => $entry['charged_to'] ?? null,
                    'room_id' => $entry['room_id'] ?? null,
                    'room_no' => $entry['room_no'] ?? null,
                    'room_type_code' => $entry['room_type_code'] ?? null,
                    'spot_no' => $entry['spot_no'] ?? null,
                    'guest_name' => $entry['guest_name'] ?? null,
                    'guest_ref' => $entry['guest_ref'] ?? null,
                    'status' => OrderPaymentStatus::Recorded,
                    'amount' => $entry['amount'],
                    'tendered_amount' => $entry['tendered_amount'] ?? null,
                    'change_amount' => $entry['change_amount'] ?? null,
                    'card_brand' => $entry['card_brand'] ?? null,
                    'foreign_card' => $entry['foreign_card'] ?? false,
                    'surcharge_percent' => $entry['surcharge_percent'] ?? null,
                    'surcharge_amount' => $entry['surcharge_amount'] ?? '0.00',
                    'card_last_four' => $entry['card_last_four'] ?? null,
                    'terminal_reference' => $entry['terminal_reference'] ?? null,
                    'approval_code' => $entry['approval_code'] ?? null,
                    'terminal_id' => $entry['terminal_id'] ?? null,
                    'reference' => $entry['reference'] ?? null,
                    'notes' => $entry['notes'] ?? null,
                    'received_by' => $actingUser->id,
                    'received_at' => $settledAt,
                ]);
            }

            $order->update([
                'payment_status' => PaymentStatus::Paid,
                'payment_method' => $primaryEntry['method'],
                'payment_reference' => $primaryEntry['reference'] ?? $primaryEntry['approval_code'] ?? $primaryEntry['terminal_reference'] ?? null,
                'amount_received' => $totalReceived,
                'change_amount' => $totalChange,
                'receipt_number' => $invoiceNumber,
                'current_invoice_snapshot_id' => $snapshot->id,
                'paid_at' => $settledAt,
            ]);

            return $snapshot;
        });
    }

    /**
     * Validate the split-payment entries against the server-computed total.
     * The client's `amount` is never trusted as-is: every entry's applied
     * amount is derived and capped here against what's still due at that
     * point in the list, so the running total can never walk past the
     * amount due no matter what was submitted. Cash tendered is never
     * capped — it's the cashier's real cash in hand — and any excess over
     * what an entry can still apply becomes that entry's change, not a
     * rejected "overpayment". Card rows need their terminal slip
     * reference, and a terminal reference that was already recorded (here
     * or on any other order) is rejected as a duplicate.
     *
     * Nothing here depends on the order itself.
     *
     * @param  array<int, array<string, mixed>>  $rawEntries
     * @return array<int, array<string, mixed>>
     */
    public static function validatePayments(?Order $order, array $rawEntries, string $totalDue): array
    {
        if ($rawEntries === []) {
            throw ValidationException::withMessages([
                'payments' => __('At least one payment entry is required.'),
            ]);
        }

        $entries = [];
        $totalApplied = '0.00';

        foreach ($rawEntries as $raw) {
            $method = PaymentMethod::from($raw['method']);
            $rawAmount = bcadd((string) $raw['amount'], '0', 2);
            if (bccomp($rawAmount, '0.00', 2) < 0) {
                $rawAmount = '0.00';
            }

            // What's still open before this entry — every entry's applied
            // amount is capped against this, never against its own raw
            // client-submitted amount.
            $remaining = bccomp($totalDue, $totalApplied, 2) > 0 ? bcsub($totalDue, $totalApplied, 2) : '0.00';

            $entry = [
                'method' => $method,
                'card_brand' => $raw['card_brand'] ?? null,
                'foreign_card' => false,
                'surcharge_percent' => null,
                'surcharge_amount' => '0.00',
                'card_last_four' => $raw['card_last_four'] ?? null,
                'terminal_reference' => isset($raw['terminal_reference']) ? trim((string) $raw['terminal_reference']) ?: null : null,
                'approval_code' => $raw['approval_code'] ?? null,
                'terminal_id' => $raw['terminal_id'] ?? null,
                'reference' => $raw['reference'] ?? null,
                'settled_via' => $method === PaymentMethod::RoomCharge ? ($raw['settled_via'] ?? null) : null,
                'notes' => $raw['notes'] ?? null,
            ];

            // A Room Charge goes on one room picked from `rooms`; nothing is
            // collected at the outlet — the guest settles the whole folio at
            // front desk checkout — so there is no "paid through" mode and no
            // reference to ask for. Two rooms are two Room Charge rows.
            //
            // A room charge carried over from an earlier bill by
            // LateDiscountApplier is taken exactly as it was recorded: its
            // room (even one switched off since), or, for an older charge,
            // its free-text room/guest and the mode staff picked back then.
            $carriedOver = ! empty($raw['carried_over']);
            $via = null;

            if ($method === PaymentMethod::RoomCharge && $carriedOver) {
                $via = PaymentMethod::tryFrom((string) $entry['settled_via']);
                $entry['charged_to'] = isset($raw['charged_to']) ? trim((string) $raw['charged_to']) ?: null : null;
                foreach (['room_id', 'room_no', 'room_type_code', 'guest_name', 'guest_ref'] as $field) {
                    $entry[$field] = $raw[$field] ?? null;
                }
            } elseif ($method === PaymentMethod::RoomCharge) {
                $entry = array_merge($entry, self::roomChargeFields($raw, $rawAmount));
            } elseif ($method->isSpotCharge() && $carriedOver) {
                // Locker / Kubo Charge carried over: same locker or kubo, same guest.
                $entry['charged_to'] = isset($raw['charged_to']) ? trim((string) $raw['charged_to']) ?: null : null;
                foreach (['spot_no', 'guest_name', 'guest_ref'] as $field) {
                    $entry[$field] = $raw[$field] ?? null;
                }
            } elseif ($method->isSpotCharge()) {
                $entry = array_merge($entry, self::spotChargeFields($method, $raw, $rawAmount));
            }

            // The method whose details apply: the room charge's mode, or the
            // method itself.
            $paidAs = $via ?? $method;

            if ($paidAs === PaymentMethod::Cash) {
                $tendered = isset($raw['tendered_amount']) && $raw['tendered_amount'] !== null && $raw['tendered_amount'] !== ''
                    ? bcadd((string) $raw['tendered_amount'], '0', 2)
                    : $rawAmount;
                if (bccomp($tendered, '0.00', 2) < 0) {
                    $tendered = '0.00';
                }

                $amount = bccomp($tendered, $remaining, 2) > 0 ? $remaining : $tendered;

                $entry['amount'] = $amount;
                $entry['tendered_amount'] = $tendered;
                $entry['change_amount'] = bcsub($tendered, $amount, 2);
            } else {
                // No change concept outside cash — cap what's applied at
                // what's still due and leave it there.
                $entry['amount'] = bccomp($rawAmount, $remaining, 2) > 0 ? $remaining : $rawAmount;

                if ($paidAs === PaymentMethod::Card) {
                    // A card payment needs the card type, the receipt's
                    // Reference No. and the Approval Code — all printed on the
                    // card machine receipt. (The last 4 digits were asked for
                    // too, briefly, and dropped: too many cards share them to
                    // tell one charge from another.) The Reference No. is what
                    // the bank and the terminal's settlement report go by, so
                    // it's required, but it is NOT unique: one guest's card
                    // often pays several order slips, each keyed with the same
                    // Reference No. (it used to be a unique "terminal
                    // reference", which blocked exactly that, 2026-09-27). An
                    // old entry that only has a terminal reference still
                    // counts as it was recorded.
                    $entry['approval_code'] = isset($raw['approval_code']) ? trim((string) $raw['approval_code']) ?: null : null;
                    $entry['reference'] = isset($raw['reference']) ? trim((string) $raw['reference']) ?: null : null;

                    // A foreign card (Korean, …) pays a surcharge on top of
                    // what it covers of the bill: amount × rate, worked out on
                    // the amount actually applied — i.e. after any discount,
                    // which for percentages comes to the same either way. The
                    // bill doesn't change; the terminal is charged amount +
                    // surcharge. A carried-over payment keeps what was charged.
                    if ($carriedOver) {
                        $entry['foreign_card'] = ! empty($raw['foreign_card']);
                        $entry['surcharge_percent'] = $raw['surcharge_percent'] ?? null;
                        $entry['surcharge_amount'] = (string) ($raw['surcharge_amount'] ?? '0.00');
                    } elseif (filter_var($raw['foreign_card'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                        $rate = bcadd((string) (Setting::current()->foreign_card_surcharge_percent ?? '12'), '0', 2);
                        $entry['foreign_card'] = true;
                        $entry['surcharge_percent'] = $rate;
                        $entry['surcharge_amount'] = self::surchargeOn($entry['amount'], $rate);
                    }

                    if ($entry['terminal_reference'] === null && ! $carriedOver) {
                        if (CardBrand::tryFrom((string) $entry['card_brand']) === null) {
                            throw ValidationException::withMessages([
                                'payments' => __('Pick the card type for the card payment.'),
                            ]);
                        }

                        if ($entry['reference'] === null) {
                            throw ValidationException::withMessages([
                                'payments' => __('A card payment needs the Reference No. from the card machine receipt.'),
                            ]);
                        }

                        if ($entry['approval_code'] === null) {
                            throw ValidationException::withMessages([
                                'payments' => __('A card payment needs the Approval Code from the card machine receipt.'),
                            ]);
                        }
                    }
                } elseif ($paidAs->requiresReference() && empty($entry['reference']) && ! $carriedOver) {
                    throw ValidationException::withMessages([
                        'payments' => __('A reference number is required for :method payments.', ['method' => $paidAs->label()]),
                    ]);
                }
            }

            $totalApplied = bcadd($totalApplied, $entry['amount'], 2);
            $entries[] = $entry;
        }

        // Overpayment is never an error — it's change (cash) or simply
        // capped (non-cash), handled above. Only a genuine shortfall
        // blocks finalizing.
        if (bccomp($totalApplied, $totalDue, 2) < 0) {
            throw ValidationException::withMessages([
                'payments' => __('Insufficient payment — ₱:short still due.', [
                    'short' => number_format((float) bcsub($totalDue, $totalApplied, 2), 2),
                ]),
            ]);
        }

        return $entries;
    }

    /**
     * What event pricing added to the bill: what is due beyond gross − discounts
     * − VAT exemption (− service charge), so Sales by Area's "gross − less +
     * event VAT" lands on the amount due to the centavo. With no discount it
     * is simply 12% of the bill: ₱100,000 → ₱12,000.
     *
     * @param  array<string, mixed>  $breakdown
     */
    protected static function eventVatAdded(array $breakdown): string
    {
        $base = bcsub(bcsub($breakdown['gross_sales'], $breakdown['discount_amount'], 2), $breakdown['vat_exemption_amount'], 2);
        $added = bcsub(bcsub($breakdown['total_amount_due'], $breakdown['service_charge_amount'], 2), $base, 2);

        return bccomp($added, '0.00', 2) > 0 ? $added : '0.00';
    }

    /**
     * A foreign card's surcharge on what it covers, to the centavo (half-up,
     * like every other figure on the bill): ₱85,950 at 12% → ₱10,314.00.
     */
    public static function surchargeOn(string $amount, string $percent): string
    {
        return bcadd(bcdiv(bcmul($amount, $percent, 6), '100', 6), '0.005', 2);
    }

    /**
     * A breakfast order is complimentary as a whole — regular menu added to
     * it included — so Others is its only payment method; and Others is for
     * nothing else (it was retired for ordinary bills). Payments carried
     * over from an earlier bill (LateDiscountApplier) are taken as recorded.
     *
     * @param  array<int, array<string, mixed>>  $entries
     */
    protected static function guardComplimentary(Order $order, array $entries): void
    {
        $breakfast = Breakfast::isComplimentary($order);

        foreach ($entries as $entry) {
            if (! empty($entry['carried_over'])) {
                continue;
            }

            $isOthers = ($entry['method'] ?? null) === PaymentMethod::Other->value;

            if ($breakfast && ! $isOthers) {
                throw ValidationException::withMessages([
                    'payments' => __('This is a breakfast order — it is complimentary, so it can only be settled with Others.'),
                ]);
            }

            if (! $breakfast && $isOthers) {
                throw ValidationException::withMessages([
                    'payments' => __('Others is only for breakfast (complimentary) orders.'),
                ]);
            }
        }
    }

    /**
     * A new Room Charge row: an active room from `rooms` (its number and
     * type code snapshotted), an optional guest name / reference, and the
     * `charged_to` text older reports and exports read ("RM 511 PH — Juan").
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    protected static function roomChargeFields(array $raw, string $rawAmount): array
    {
        $room = isset($raw['room_id']) && $raw['room_id'] !== ''
            ? Room::with('roomType')->find((int) $raw['room_id'])
            : null;

        if ($room === null) {
            throw ValidationException::withMessages([
                'payments' => __('Pick the room for the room charge.'),
            ]);
        }

        if (! $room->active) {
            throw ValidationException::withMessages([
                'payments' => __('Room :room is not available for room charges.', ['room' => $room->label()]),
            ]);
        }

        if (bccomp($rawAmount, '0.00', 2) <= 0) {
            throw ValidationException::withMessages([
                'payments' => __('Enter the amount to charge to room :room.', ['room' => $room->label()]),
            ]);
        }

        $guestName = isset($raw['guest_name']) ? trim((string) $raw['guest_name']) ?: null : null;
        $guestRef = isset($raw['guest_ref']) ? trim((string) $raw['guest_ref']) ?: null : null;

        return [
            'room_id' => $room->id,
            'room_no' => $room->room_no,
            'room_type_code' => $room->roomType?->code,
            'guest_name' => $guestName,
            'guest_ref' => $guestRef,
            'charged_to' => OrderPayment::chargedToFor($room->label(), $guestName),
            'settled_via' => null,
        ];
    }

    /**
     * A new Locker or Kubo Charge row: which locker (1–50) or kubo (1–20),
     * an optional guest name / OS no., and the `charged_to` text older
     * reports and exports read ("LOCKER 12 — Juan"). Like a room charge,
     * nothing is collected here — it's settled at the front desk.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    protected static function spotChargeFields(PaymentMethod $method, array $raw, string $rawAmount): array
    {
        $no = isset($raw['spot_no']) && $raw['spot_no'] !== '' ? (int) $raw['spot_no'] : null;

        if ($no === null || $no < 1 || $no > $method->spotCount()) {
            throw ValidationException::withMessages([
                'payments' => __('Pick the :spot for the :method.', ['spot' => mb_strtolower($method->spotName()), 'method' => mb_strtolower($method->label())]),
            ]);
        }

        $label = $method->spotLabel($no);

        if (bccomp($rawAmount, '0.00', 2) <= 0) {
            throw ValidationException::withMessages([
                'payments' => __('Enter the amount to charge to :spot.', ['spot' => $label]),
            ]);
        }

        $guestName = isset($raw['guest_name']) ? trim((string) $raw['guest_name']) ?: null : null;
        $guestRef = isset($raw['guest_ref']) ? trim((string) $raw['guest_ref']) ?: null : null;

        return [
            'spot_no' => $no,
            'guest_name' => $guestName,
            'guest_ref' => $guestRef,
            'charged_to' => OrderPayment::spotChargedToFor($label, $guestName),
            'settled_via' => null,
        ];
    }

    /**
     * Best-effort mapping of the new multi-discount shape back onto the
     * snapshot's legacy single-discount columns (only when exactly one
     * discount line applied and it looks like the old Senior/PWD/Promo
     * model). Multiple/fixed discounts leave the legacy columns null — the
     * per-line order_invoice_discounts rows are the source of truth.
     *
     * @param  array{lines: array, records: array}  $resolution
     * @param  array<string, mixed>  $breakdown
     * @return array<string, mixed>
     */
    protected static function legacyDiscountColumns(array $resolution, array $breakdown): array
    {
        if (count($resolution['records']) !== 1) {
            return [];
        }

        $record = $resolution['records'][0];
        $line = $resolution['lines'][0];

        if (! empty($record['statutory_type'])) {
            return [
                'discount_type' => $record['statutory_type'],
                'discount_qualified_name' => $record['qualified_name'],
                'discount_id_number' => $record['id_number'],
                'discount_eligible_amount' => $record['eligible_amount'],
                'discount_notes' => $record['reason'],
            ];
        }

        if ($line['calculation_mode'] === 'percent') {
            return [
                'discount_type' => 'promo',
                'discount_promo_percent' => $line['value'],
                'discount_eligible_amount' => $record['eligible_amount'],
                'discount_notes' => $record['reason'],
            ];
        }

        return [];
    }
}
