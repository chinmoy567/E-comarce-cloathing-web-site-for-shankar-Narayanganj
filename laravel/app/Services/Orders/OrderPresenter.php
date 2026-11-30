<?php

namespace App\Services\Orders;

use App\Enums\PaymentMethod;
use App\Models\Order;

/**
 * The customer-safe shape of a just-placed order (spec 11 CreateOrderResponse). It never carries a storage path,
 * a payment-proof id, a customer id or the internal zone code (02-customer 2.9.6, 04-courier 4.16).
 */
final class OrderPresenter
{
    /** @return array<string, mixed> */
    public static function created(Order $order): array
    {
        $body = [
            'orderNumber' => $order->order_number,
            'paymentMethod' => $order->payment_method->value,
            'orderStatus' => $order->order_status->value,
            'paymentStatus' => $order->payment_status->value,
            'shipmentStatus' => 'NOT_CREATED',
            'subtotal' => $order->subtotal,
            'discountAmount' => $order->discount_amount ?? '0.00',
            'shippingAmount' => $order->shipping_amount,
            'totalAmount' => $order->total_amount,
            'appliedCoupon' => $order->coupon_code === null ? null : ['code' => $order->coupon_code, 'discountAmount' => $order->discount_amount],
            'confirmationUrl' => route('checkout.confirmation', $order->order_number),
        ];

        if ($order->payment_method === PaymentMethod::BKASH) {
            $body['bkash'] = self::bkash($order->total_amount);
        } else {
            $body['cod'] = ['message' => self::COD_MESSAGE, 'amountDue' => $order->total_amount];
        }

        return $body;
    }

    public const COD_MESSAGE = 'Our customer-care representative will call to confirm your order.';

    /** @return array{merchantNumber: string, amountToSend: string, instructions: list<string>} */
    public static function bkash(string $amount): array
    {
        $number = (string) config('frabrilike.checkout.bkash_merchant_number');

        return [
            'merchantNumber' => $number,
            'amountToSend' => $amount,
            'instructions' => [
                'Open your bKash app and choose Send Money.',
                "Send exactly ৳ {$amount} to {$number}.",
                'Enter the Transaction ID from your bKash confirmation below, and add a screenshot if you can.',
                'We confirm your order after we verify the payment.',
            ],
        ];
    }
}
