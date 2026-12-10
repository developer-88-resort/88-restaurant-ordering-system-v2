<?php

namespace App\Enums;

/**
 * Which POS an Admin/Staff account works in — and, on the ordering data
 * (menu, spaces, orders, quotations), which POS a row belongs to.
 *
 * Restaurant is the main ordering system (Korean Restaurant, Ihawan) on the
 * main domain. Massage, Minibar and Cosmetics share the second POS on its own
 * subdomain (config('app.pos_host')): same ordering system, same screens,
 * but each sees only its own menu, spaces and orders, and an account of one
 * never gets into the other's. A Superadmin has no department and sees
 * every one (switching between Massage and Minibar on the POS). Reports stay
 * combined for every Admin. See App\Support\CurrentDepartment.
 */
enum Department: string
{
    case Restaurant = 'restaurant';
    case Massage = 'massage';
    case Minibar = 'minibar';
    case Cosmetics = 'cosmetics';

    public function label(): string
    {
        return match ($this) {
            self::Restaurant => __('Restaurant'),
            self::Massage => __('Massage'),
            self::Minibar => __('Minibar'),
            self::Cosmetics => __('Cosmetics'),
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Restaurant => __('Korean Restaurant and Ihawan: orders, kitchen, menu and spaces on the main system.'),
            self::Massage => __('Massage POS only. No access to the restaurant or the Minibar.'),
            self::Minibar => __('Minibar POS only. No access to the restaurant or Massage.'),
            self::Cosmetics => __('Cosmetics POS only. No access to the restaurant, Massage or the Minibar.'),
        };
    }

    /**
     * Whether this department runs on the second POS (the subdomain) rather
     * than the main restaurant system.
     */
    public function isPos(): bool
    {
        return $this !== self::Restaurant;
    }

    /**
     * Whether this department has a Kitchen board: the restaurant, and the
     * Minibar (it prepares its orders). Massage and Cosmetics don't.
     */
    public function hasKitchen(): bool
    {
        return in_array($this, [self::Restaurant, self::Minibar], true);
    }

    /**
     * @return list<self>
     */
    public static function posCases(): array
    {
        return array_values(array_filter(self::cases(), fn (self $department) => $department->isPos()));
    }

    /**
     * Start of this POS's order numbers ("88-1016-001" for the restaurant,
     * "MS-1016-001" for Massage), so the slips of the two systems can never
     * be mistaken for each other.
     */
    public function orderNumberPrefix(): string
    {
        return match ($this) {
            self::Restaurant => '88',
            self::Massage => 'MS',
            self::Minibar => 'MB',
            self::Cosmetics => 'CS',
        };
    }

    /**
     * Added after the Settings invoice prefix ("88HSR-MS-001"); the
     * restaurant keeps the plain prefix and its running count.
     */
    public function invoiceSuffix(): ?string
    {
        return match ($this) {
            self::Restaurant => null,
            self::Massage => 'MS',
            self::Minibar => 'MB',
            self::Cosmetics => 'CS',
        };
    }

    /**
     * The private websocket channel for this POS's live updates
     * ("kitchen.minibar"), so one POS's badge counts and refreshes never
     * reach the other's screens.
     */
    public function channel(string $name): string
    {
        return $name.'.'.$this->value;
    }
}
