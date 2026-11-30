<?php

namespace App\Http\Requests\Admin\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentStatus;
use App\Http\Requests\ListRequest;
use App\Services\Orders\AdminOrderService;
use Illuminate\Validation\Rule;

/** Page, tab, filters and sort of the back-office order list (spec 13, 05-admin-operations 5.2, 03-payment-order 3.4). */
final class OrderListRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:order.view on the route
    }

    protected function filters(): array
    {
        return [
            'tab' => ['sometimes', 'nullable', Rule::in(array_keys(AdminOrderService::tabs()))],
            'order_status' => ['sometimes', 'array', 'max:10'],
            'order_status.*' => [Rule::enum(OrderStatus::class)],
            'payment_status' => ['sometimes', 'array', 'max:10'],
            'payment_status.*' => [Rule::enum(PaymentStatus::class)],
            'shipment_status' => ['sometimes', 'array', 'max:12'],
            'shipment_status.*' => [Rule::enum(ShipmentStatus::class)],
            'payment_method' => ['sometimes', 'nullable', Rule::enum(PaymentMethod::class)],
            'guest' => ['sometimes', 'nullable', Rule::in(['0', '1'])],
            'has_coupon' => ['sometimes', 'nullable', Rule::in(['0', '1'])],
            'cod_discrepancy' => ['sometimes', 'nullable', Rule::in(['0', '1'])],
            'stale' => ['sometimes', 'nullable', Rule::in(['0', '1'])],
            'attention' => ['sometimes', 'nullable', Rule::in(['0', '1'])],
            'placed_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'placed_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:placed_from'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'sort' => ['sometimes', 'nullable', Rule::in(['placed', 'amount', 'rejected'])],
            'direction' => ['sometimes', 'nullable', Rule::in(['asc', 'desc'])],
        ];
    }

    /** @return array<string, mixed> */
    public function filterValues(): array
    {
        $v = $this->validated();
        $flag = fn (string $key) => isset($v[$key]) && $v[$key] !== '' ? $v[$key] === '1' : null;

        return [
            'tab' => $v['tab'] ?? 'all',
            'order_status' => $v['order_status'] ?? [],
            'payment_status' => $v['payment_status'] ?? [],
            'shipment_status' => $v['shipment_status'] ?? [],
            'payment_method' => $v['payment_method'] ?? null,
            'guest' => $flag('guest'),
            'has_coupon' => $flag('has_coupon'),
            'cod_discrepancy' => (bool) $flag('cod_discrepancy'),
            'stale' => (bool) $flag('stale'),
            'attention' => (bool) $flag('attention'),
            'placed_from' => $v['placed_from'] ?? null,
            'placed_to' => $v['placed_to'] ?? null,
            'q' => isset($v['q']) && trim($v['q']) !== '' ? trim($v['q']) : null,
            'sort' => $v['sort'] ?? 'placed',
            'direction' => $v['direction'] ?? 'desc',
        ];
    }
}
