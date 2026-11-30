<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Enums\PermissionKey as K;
use App\Enums\ShipmentStatus as S;
use BackedEnum;

/**
 * The three transition tables of 07-order-state-machine 5.21, as data. A direct transcription: a pair that is not
 * listed is invalid, so the forbidden examples of 5.21.10 need no special case.
 *
 * Each rule: methods (null = both), actors allowed, permissions (any one of them), the actors that must give a
 * reason, and a named precondition the engine evaluates.
 */
final class Transitions
{
    public const PAYMENT_VERIFIED = 'PAYMENT_VERIFIED';

    public const PAYMENT_AWAITING_REVIEW = 'PAYMENT_AWAITING_REVIEW';

    public const SHIPMENT_DELIVERED = 'SHIPMENT_DELIVERED';

    public const SHIPMENT_RETURNED_OR_MANUAL = 'SHIPMENT_RETURNED_OR_MANUAL';

    /** @var array<string, array<string, list<array>>>|null */
    private static ?array $cache = null;

    /** @return list<array> the rules for one kind, from one status */
    public static function from(string $kind, BackedEnum $from): array
    {
        return self::tables()[$kind][$from->value] ?? [];
    }

    public static function find(string $kind, BackedEnum $from, BackedEnum $to, ?M $method): ?array
    {
        foreach (self::from($kind, $from) as $rule) {
            if ($rule['to'] === $to && ($rule['methods'] === null || ($method !== null && in_array($method, $rule['methods'], true)))) {
                return $rule;
            }
        }

        return null;
    }

    /** @return array<string, array<string, list<array>>> */
    private static function tables(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $U = TransitionContext::USER;
        $Y = TransitionContext::SYSTEM;
        $C = TransitionContext::CUSTOMER;
        $everyone = [$U, $Y, $C];

        $rules = [
            'order' => [
                // 5.21.1 / 5.21.3
                self::rule(O::PENDING_CONFIRMATION, O::CONFIRMED, [M::BKASH], [$U], [K::ORDER_CONFIRM], pre: self::PAYMENT_VERIFIED),
                self::rule(O::COD_VERIFICATION_PENDING, O::CONFIRMED, [M::COD], [$U], [K::ORDER_CONFIRM]),
                // Assumptions 2 and 3: order.update; an explicit action, or advanced by shipment creation.
                self::rule(O::CONFIRMED, O::PROCESSING, null, [$U, $Y], [K::ORDER_UPDATE]),
                self::rule(O::PROCESSING, O::DELIVERED, null, [$Y], [], pre: self::SHIPMENT_DELIVERED),
                self::rule(O::PROCESSING, O::RETURNED, null, [$Y, $U], [K::ORDER_UPDATE], reasonFrom: [$U], pre: self::SHIPMENT_RETURNED_OR_MANUAL),
                // 5.21.7: cancellation always carries an accountable reason.
                self::rule(O::PENDING_CONFIRMATION, O::CANCELLED, [M::BKASH], [$U], [K::ORDER_CANCEL], reasonFrom: $everyone),
                self::rule(O::COD_VERIFICATION_PENDING, O::CANCELLED, [M::COD], [$U], [K::ORDER_CANCEL], reasonFrom: $everyone),
                self::rule(O::CONFIRMED, O::CANCELLED, null, [$U], [K::ORDER_CANCEL], reasonFrom: $everyone),
                self::rule(O::PROCESSING, O::CANCELLED, null, [$U], [K::ORDER_CANCEL], reasonFrom: $everyone),
            ],
            'payment' => [
                // 5.21.2: the order stays PENDING_CONFIRMATION through every rejection.
                self::rule(P::PENDING_VERIFICATION, P::PAID_VERIFIED, [M::BKASH], [$U], [K::PAYMENT_VERIFY], pre: self::PAYMENT_AWAITING_REVIEW),
                self::rule(P::PENDING_VERIFICATION, P::REJECTED, [M::BKASH], [$U], [K::PAYMENT_REJECT], reasonFrom: $everyone, pre: self::PAYMENT_AWAITING_REVIEW),
                // Customer resubmission, authorised by order ownership (assumption 6).
                self::rule(P::REJECTED, P::PENDING_VERIFICATION, [M::BKASH], [$C], [], pre: self::PAYMENT_AWAITING_REVIEW),
                // 5.21.3: courier sync or manual.
                self::rule(P::PENDING_COLLECTION, P::PAID_COLLECTED, [M::COD], [$U, $Y], [K::ORDER_UPDATE]),
                self::rule(P::PENDING_COLLECTION, P::REJECTED, [M::COD], [$U], [K::ORDER_UPDATE], reasonFrom: $everyone),
            ],
            'shipment' => [
                self::rule(S::NOT_CREATED, S::CREATING, null, [$U], [K::SHIPMENT_CREATE]),
                self::rule(S::CREATING, S::CREATED, null, [$Y], []),
                self::rule(S::CREATING, S::CREATION_FAILED, null, [$Y], []),
                self::rule(S::CREATION_FAILED, S::CREATING, null, [$U], [K::SHIPMENT_RETRY, K::SHIPMENT_COURIER_CHANGE]),
                self::rule(S::CREATED, S::SHIPPED, null, [$U], [K::SHIPMENT_CREATE]),
                self::rule(S::SHIPPED, S::IN_TRANSIT, null, [$Y], []),
                self::rule(S::IN_TRANSIT, S::OUT_FOR_DELIVERY, null, [$Y], []),
                self::rule(S::OUT_FOR_DELIVERY, S::DELIVERED, null, [$Y], []),
                self::rule(S::OUT_FOR_DELIVERY, S::DELIVERY_FAILED, null, [$Y], []),
                self::rule(S::DELIVERY_FAILED, S::IN_TRANSIT, null, [$U, $Y], [K::SHIPMENT_RETRY]),
                self::rule(S::DELIVERY_FAILED, S::RETURNED, null, [$Y], []),
            ],
        ];

        $indexed = [];
        foreach ($rules as $kind => $list) {
            foreach ($list as $rule) {
                $indexed[$kind][$rule['from']->value][] = $rule;
            }
        }

        return self::$cache = $indexed;
    }

    /**
     * @param  list<M>|null  $methods
     * @param  list<string>  $actors
     * @param  list<K>  $permissions
     * @param  list<string>  $reasonFrom
     */
    private static function rule(BackedEnum $from, BackedEnum $to, ?array $methods, array $actors, array $permissions, array $reasonFrom = [], ?string $pre = null): array
    {
        return compact('from', 'to', 'methods', 'actors', 'permissions', 'reasonFrom', 'pre');
    }
}
