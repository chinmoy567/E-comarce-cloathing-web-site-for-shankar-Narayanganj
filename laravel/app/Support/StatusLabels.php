<?php

namespace App\Support;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentStatus;
use BackedEnum;

/**
 * The one label map for every status shown to a customer (03-payment-order §3.6 to §3.8). The enums stay
 * SCREAMING_SNAKE_CASE in the database and the backend; only the views turn them into Title Case through here, so two
 * pages can never word the same status differently. Also exposed to Blade as status_label().
 */
final class StatusLabels
{
    /** Words that are not simply capitalised: acronyms and small words. */
    private const SPECIAL = ['COD' => 'COD', 'FOR' => 'for', 'OF' => 'of'];

    public static function for(BackedEnum|string|null $status): string
    {
        $value = $status instanceof BackedEnum ? (string) $status->value : (string) $status;
        if ($value === '') {
            return '';
        }

        $words = array_map(
            fn (string $w) => self::SPECIAL[$w] ?? ucfirst(strtolower($w)),
            explode('_', $value),
        );

        // A label never starts lower-case, even when its first word is a small word.
        return ucfirst(implode(' ', $words));
    }

    /** @return array{order: array<string, string>, payment: array<string, string>, shipment: array<string, string>} */
    public static function all(): array
    {
        return [
            'order' => collect(OrderStatus::cases())->mapWithKeys(fn ($c) => [$c->value => self::for($c)])->all(),
            'payment' => collect(PaymentStatus::cases())->mapWithKeys(fn ($c) => [$c->value => self::for($c)])->all(),
            'shipment' => collect(ShipmentStatus::cases())->mapWithKeys(fn ($c) => [$c->value => self::for($c)])->all(),
        ];
    }
}
