<?php

namespace App\Services\Printing;

use App\Enums\Department;
use App\Models\Order;

/**
 * Which thermal printer an order's Direct Print goes to: a printer_jobs
 * row's `printer`, and the `?printer=` a bridge asks for its jobs with.
 *
 * The restaurant always prints on its kitchen printer ("restaurant", what a
 * bridge started without --printer asks for, so the restaurant PC needs no
 * change). Massage and Minibar follow config('printing.pos_direct_print'):
 * off (the default), on the restaurant kitchen printer, or on their own.
 */
class PrinterRouting
{
    public const RESTAURANT = 'restaurant';

    /** The printer for this order's slips; null when it has no Direct Print. */
    public static function printerFor(Order $order): ?string
    {
        $department = $order->department ?? Department::Restaurant;

        if (! $department->isPos()) {
            return self::RESTAURANT;
        }

        return match (config('printing.pos_direct_print.'.$department->value, 'off')) {
            'restaurant' => self::RESTAURANT,
            'own' => $department->value,
            default => null,
        };
    }

    public static function allowsDirectPrint(Order $order): bool
    {
        return self::printerFor($order) !== null;
    }

    /** A printer name a bridge may ask for: the restaurant's, or a POS's. */
    public static function isKnown(string $printer): bool
    {
        return $printer === self::RESTAURANT
            || in_array($printer, array_map(fn (Department $department) => $department->value, Department::posCases()), true);
    }
}
