<?php

namespace App\Enums;

/**
 * Which cuisine a restaurant menu category's dishes count toward in Reports
 * ("Sales by Cuisine"): Filipino food, Korean food, or Others (drinks,
 * desserts, corkage and anything that is neither).
 */
enum Cuisine: string
{
    case Filipino = 'filipino';
    case Korean = 'korean';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Filipino => __('Filipino Food'),
            self::Korean => __('Korean Food'),
            self::Other => __('Others'),
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $cuisine) => ['value' => $cuisine->value, 'label' => $cuisine->label()], self::cases());
    }
}
