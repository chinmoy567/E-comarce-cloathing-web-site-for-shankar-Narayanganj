<?php

namespace App\Services\Orders;

use App\Enums\AccountType;
use App\Enums\ActorType;
use App\Enums\CartStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StatusField;
use App\Exceptions\Conflict;
use App\Exceptions\Unprocessable;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Shipment;
use App\Services\Cart\CartPricingService;
use App\Services\Checkout\CheckoutPricing;
use App\Services\Coupons\CouponService;
use App\Services\Coupons\CouponValidator;
use App\Services\Customers\CustomerService;
use App\Services\Customers\ProfileCompleteness;
use App\Support\CustomerAddress;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Order creation (spec 11): the most load-bearing function in the system.
 *
 * One DB::transaction() covers: the cart lock, the customer reference, the cart re-read at today's prices, the
 * coupon revalidated from scratch, the server-side total, the order and its lines, the shipment row, the three
 * history rows, the coupon redemption and the cart conversion. Any failure rolls all of it back, so no half
 * order can exist (03-payment-order 3).
 *
 * Nothing money-shaped comes from the caller (10-coupon 8.16). No stock moves here: stock leaves at CONFIRMED
 * (05-admin 5.1, spec 12). No status is written except the fixed initial values (07-order-state-machine 5.21).
 *
 * Idempotency (03-payment-order 3.1) is the unique orders.idempotency_key plus two hashes stored on the order:
 * the same key with the same request is a replay (the original order, no second row); the same key with a
 * different request or cart is IDEMPOTENCY_KEY_REUSED; a duplicate still in flight is REQUEST_IN_PROGRESS.
 */
final class OrderCreationService
{
    private const LOCK_SECONDS = 30;

    public function __construct(
        private readonly GuestCheckoutValidator $guestValidator,
        private readonly CustomerService $customers,
        private readonly CartPricingService $cartPricing,
        private readonly CheckoutPricing $pricing,
        private readonly CouponService $coupons,
    ) {}

    /**
     * @throws Conflict REQUEST_IN_PROGRESS | ITEMS_UNAVAILABLE
     * @throws Unprocessable IDEMPOTENCY_KEY_REUSED | PROFILE_INCOMPLETE | GUEST_FIELDS_INVALID | CART_EMPTY | COUPON_INVALID | PAYMENT_METHOD_UNAVAILABLE
     */
    public function createOrder(CreateOrderCommand $command): OrderOutcome
    {
        // Step 0: idempotency. The lock turns an in-flight duplicate (a double click) into a clean 409; the unique
        // key on orders is the backstop if the lock ever expires.
        $lock = Cache::lock('order-create:'.hash('sha256', $command->idempotencyKey), self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw Conflict::withCode('REQUEST_IN_PROGRESS', 'Your order is already being placed. Please wait a moment.');
        }

        try {
            return $this->createLocked($command);
        } finally {
            $lock->release();
        }
    }

    private function createLocked(CreateOrderCommand $command): OrderOutcome
    {
        $requestHash = $this->requestFingerprint($command);

        $existing = Order::query()->where('idempotency_key', $command->idempotencyKey)->first();
        if ($existing !== null) {
            return $this->replay($existing, $requestHash, $command->cart);
        }

        // Step 1: validate the caller. A guest is checked in 02-customer 2.9.3's order, fail-fast, before any write.
        $guest = $command->customerId === null ? $this->guestValidator->validate($command->guest ?? []) : null;

        $this->assertPaymentMethodAvailable($command->paymentMethod);

        try {
            $order = DB::transaction(fn () => $this->place($command, $guest, $requestHash));
        } catch (UniqueConstraintViolationException $e) {
            // Lost a race on the idempotency key after the lock expired: it is a replay, not a second order.
            if (str_contains($e->getMessage(), 'orders_idempotency_key_key')) {
                $existing = Order::query()->where('idempotency_key', $command->idempotencyKey)->first();
                if ($existing !== null) {
                    return $this->replay($existing, $requestHash, $command->cart);
                }
            }
            throw $e;
        }

        return new OrderOutcome($order, false);
    }

    /**
     * @param  ?array{full_name: string, phone_number: string, email: ?string, address: CustomerAddress}  $guest
     */
    private function place(CreateOrderCommand $command, ?array $guest, string $requestHash): Order
    {
        // The cart is locked first, so two requests for one cart queue here and the second sees it CONVERTED.
        $cart = $command->cart === null ? null : Cart::query()->whereKey($command->cart->id)->lockForUpdate()->first();
        if ($cart === null || $cart->status !== CartStatus::ACTIVE) {
            throw Unprocessable::withCode('CART_EMPTY', 'Your cart is empty.');
        }

        // Step 2: the customer reference (02-customer 2.9.4).
        [$customer, $address, $fullName, $phone, $isRegistered] = $this->resolveCustomer($command, $guest);

        // Step 3: re-read the cart at today's catalogue prices.
        $priced = $this->cartPricing->resolveCartForPricing($cart->id);
        if ($priced->lines === []) {
            throw Unprocessable::withCode('CART_EMPTY', 'Your cart is empty.');
        }
        if ($priced->unavailable !== []) {
            throw Conflict::withCode('ITEMS_UNAVAILABLE', 'Some items in your cart are no longer available.', array_map(
                fn (array $line) => ['field' => 'cart.'.$line['variant_id'], 'message' => $line['reason'] === 'OUT_OF_STOCK' ? 'Out of stock.' : 'No longer available.'],
                $priced->unavailable,
            ));
        }

        // Steps 4 and 5: coupon from scratch, then shipping on the discounted subtotal, then the total.
        $now = CarbonImmutable::now();
        $code = $command->couponCode === null || trim($command->couponCode) === '' ? null : trim($command->couponCode);
        if ($code !== null) {
            // Take the coupon's write lock BEFORE anything reads or references it. Inserting the order takes a shared
            // lock on the coupon row (its foreign key); two orders holding that and both asking for the exclusive lock
            // in recordCouponUsage() would deadlock. Locked first, the redeemers queue here instead, and the
            // revalidation below sees the counter as the previous winner left it.
            Coupon::query()->where('code', CouponValidator::normalize($code))->lockForUpdate()->value('id');
        }
        $priceResult = $this->pricing->priceCheckout($priced, $code, $address->district, $address->areaUnitType, $customer->id, $isRegistered, $now, recordUnmatched: true);
        if ($code !== null && $priceResult->couponCode === null) {
            // 10-coupon 8.15b: fail with the specific message; never a silent no-discount order.
            throw Unprocessable::withCode('COUPON_INVALID', (string) $priceResult->couponMessage, [['field' => 'coupon_code', 'message' => (string) $priceResult->couponMessage]]);
        }

        // Step 7: the order. Statuses are the fixed initial values for the method (07-order-state-machine 5.21).
        $bkash = $command->paymentMethod === PaymentMethod::BKASH;
        $order = new Order;
        $order->forceFill([
            'order_number' => $this->newOrderNumber($now),
            'customer_id' => $customer->id,
            'payment_method' => $command->paymentMethod,
            'order_status' => $bkash ? OrderStatus::PENDING_CONFIRMATION : OrderStatus::COD_VERIFICATION_PENDING,
            'payment_status' => $bkash ? PaymentStatus::PENDING_VERIFICATION : PaymentStatus::PENDING_COLLECTION,
            'subtotal' => $priceResult->subtotal,
            'shipping_amount' => $priceResult->shipping->amount,
            'shipping_zone_code' => $priceResult->shipping->zoneCode,
            'coupon_id' => $priceResult->couponId,
            'discount_amount' => $priceResult->couponId === null ? null : $priceResult->discountAmount,
            'total_amount' => $priceResult->totalAmount,
            'coupon_code' => $priceResult->couponCode,
            'discount_type' => $priceResult->couponDiscountType,
            'eligible_subtotal' => $priceResult->couponEligibleSubtotal,
            'full_name' => $fullName,
            'phone_number' => $phone,
            ...$address->toColumns(),
            'delivery_instructions' => $command->deliveryInstructions,
            'idempotency_key' => $command->idempotencyKey,
            'request_fingerprint' => $requestHash,
            'cart_fingerprint' => $this->cartFingerprint($priced->lines),
        ])->save();

        foreach ($priced->lines as $line) {
            OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $line['product_id'],
                'product_variant_id' => $line['variant_id'],
                'product_name' => $line['product_name'],
                'variant_description' => $line['variant_label'],
                'unit_price' => $line['unit_price'],
                'quantity' => $line['quantity'],
                'line_total' => $line['line_total'],
            ]);
        }

        Shipment::query()->forceCreate(['order_id' => $order->id, 'shipment_status' => ShipmentStatus::NOT_CREATED]);

        foreach ([
            [StatusField::ORDER_STATUS, $order->order_status->value],
            [StatusField::PAYMENT_STATUS, $order->payment_status->value],
            [StatusField::SHIPMENT_STATUS, ShipmentStatus::NOT_CREATED->value],
        ] as [$field, $status]) {
            OrderStatusHistory::query()->create([
                'order_id' => $order->id,
                'status_field' => $field,
                'previous_status' => null,
                'new_status' => $status,
                'reason' => 'Order placed',
                'actor_type' => ActorType::SYSTEM,
            ]);
        }

        // Step 8: the coupon redemption, in this same transaction (10-coupon 8.25/8.26). The loser of a race for
        // the last redemption rolls the whole order back.
        if ($priceResult->couponId !== null) {
            $perCustomer = Coupon::query()->whereKey($priceResult->couponId)->value('per_customer_limit');
            $usage = $this->coupons->recordCouponUsage($priceResult->couponId, $order->id, $customer->id, $priceResult->discountAmount, $perCustomer === null ? null : (int) $perCustomer);
            if (! $usage->ok) {
                throw Unprocessable::withCode('COUPON_INVALID', (string) $usage->message(), [['field' => 'coupon_code', 'message' => (string) $usage->message()]]);
            }
        }

        // Step 9: the cart is consumed, so a stale checkout page cannot order it again.
        $cart->forceFill(['status' => CartStatus::CONVERTED, 'converted_order_id' => $order->id])->save();

        return $order->refresh();
    }

    /**
     * @param  ?array{full_name: string, phone_number: string, email: ?string, address: CustomerAddress}  $guest
     * @return array{0: Customer, 1: CustomerAddress, 2: string, 3: string, 4: bool}
     */
    private function resolveCustomer(CreateOrderCommand $command, ?array $guest): array
    {
        if ($command->customerId !== null) {
            // Registered: the saved profile is the address, never the request body (02-customer 2.3).
            $customer = Customer::query()->find($command->customerId) ?? throw Unprocessable::withCode('PROFILE_INCOMPLETE', 'Your account could not be found.');
            $check = ProfileCompleteness::evaluate($customer);
            if (! $check['complete']) {
                throw Unprocessable::withCode(
                    'PROFILE_INCOMPLETE',
                    'Please complete your profile before placing an order.',
                    array_map(fn (string $f) => ['field' => $f, 'message' => 'is required'], $check['missingFields']),
                );
            }

            return [$customer, $customer->address(), $customer->full_name, $customer->phone_number, true];
        }

        // Guest: create or reuse the customer reference for this phone. No login is created. An existing
        // REGISTERED record keeps its own profile: the guest's name and address are not written over it.
        $existing = $this->customers->findByPhone($guest['phone_number']);
        if ($existing !== null && $existing->account_type === AccountType::REGISTERED) {
            // Not signed in, so no registered-only coupon eligibility: typing a registered phone proves nothing.
            return [$existing, $guest['address'], $guest['full_name'], $guest['phone_number'], false];
        }

        $customer = $this->customers->upsertByPhone($guest['full_name'], $guest['phone_number'], $guest['email'], $guest['address'], AccountType::GUEST);

        return [$customer, $guest['address'], $guest['full_name'], $guest['phone_number'], false];
    }

    private function assertPaymentMethodAvailable(PaymentMethod $method): void
    {
        $available = match ($method) {
            PaymentMethod::COD => (bool) config('frabrilike.checkout.cod_enabled'),
            PaymentMethod::BKASH => trim((string) config('frabrilike.checkout.bkash_merchant_number')) !== '',
        };
        if (! $available) {
            throw Unprocessable::withCode('PAYMENT_METHOD_UNAVAILABLE', 'This payment method is not available right now.', [['field' => 'payment_method', 'message' => 'Not available.']]);
        }
    }

    // ---- idempotency --------------------------------------------------------------------------

    private function replay(Order $existing, string $requestHash, ?Cart $cart): OrderOutcome
    {
        if (! hash_equals((string) $existing->request_fingerprint, $requestHash)) {
            throw Unprocessable::withCode('IDEMPOTENCY_KEY_REUSED', 'This request does not match the order already placed with this key.');
        }

        // The original cart was converted, so a live cart here means the visitor started a different order.
        if ($cart !== null && $cart->status === CartStatus::ACTIVE) {
            $lines = $this->cartPricing->resolveCartForPricing($cart->id)->lines;
            if ($lines !== [] && ! hash_equals((string) $existing->cart_fingerprint, $this->cartFingerprint($lines))) {
                throw Unprocessable::withCode('IDEMPOTENCY_KEY_REUSED', 'This request does not match the order already placed with this key.');
            }
        }

        return new OrderOutcome($existing, true);
    }

    /** A hash of what the caller asked for (never money, which they cannot send). No personal data is kept in the clear. */
    private function requestFingerprint(CreateOrderCommand $c): string
    {
        $guest = $c->guest === null ? null : collect($c->guest)->map(fn ($v) => is_string($v) ? trim($v) : $v)->sortKeys()->all();

        return hash('sha256', json_encode([
            'method' => $c->paymentMethod->value,
            'coupon' => $c->couponCode === null ? null : Str::upper(trim($c->couponCode)),
            'instructions' => $c->deliveryInstructions === null ? null : trim($c->deliveryInstructions),
            'customer' => $c->customerId,
            'guest' => $guest,
        ], JSON_THROW_ON_ERROR));
    }

    /** @param list<array<string, mixed>> $lines */
    private function cartFingerprint(array $lines): string
    {
        $pairs = array_map(fn (array $l) => $l['variant_id'].':'.$l['quantity'], $lines);
        sort($pairs);

        return hash('sha256', implode('|', $pairs));
    }

    /**
     * FBK-YYYYMMDD-XXXXXX (the legacy format, kept so imported orders and new ones read alike). The alphabet drops
     * 0/O/1/I. A collision is astronomically unlikely and the unique key on order_number is the real guarantee.
     */
    private function newOrderNumber(CarbonImmutable $now): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $suffix = '';
            for ($i = 0; $i < 6; $i++) {
                $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $number = 'FBK-'.$now->utc()->format('Ymd').'-'.$suffix;
        } while (Order::query()->where('order_number', $number)->exists());

        return $number;
    }
}
