<?php

namespace App\Services\Customers;

use App\Enums\ActorType;
use App\Enums\PaymentStatus;
use App\Exceptions\NotFound;
use App\Exceptions\ValidationFailed;
use App\Models\Customer;
use App\Models\GeoDistrict;
use App\Models\GeoDivision;
use App\Models\Order;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Customer management for the back office (spec 13, 05-admin-operations 5.7). Reads only, plus one narrow
 * contact/address correction that goes through CustomerService, the single writer of the customers table. Nothing
 * here touches account_type, the phone number or the login record: promotion from guest to registered is the
 * customer's own phone-verified flow (02-customer 2.9.8).
 */
final class CustomerAdminService
{
    public function __construct(
        private readonly CustomerService $customers,
        private readonly AuditLogger $audit,
    ) {}

    /** @param array{q: ?string, account_type: ?string} $f */
    public function paginate(array $f, int $perPage, int $page): LengthAwarePaginator
    {
        $query = Customer::query()
            ->withCount('orders')
            ->when($f['account_type'], fn ($q, $type) => $q->where('account_type', $type))
            ->when($f['q'], function ($q, $term) {
                $like = '%'.addcslashes($term, '\\%_').'%';
                $q->where(fn ($s) => $s->where('full_name', 'like', $like)->orWhere('phone_number', 'like', $like)->orWhere('email', 'like', $like));
            });

        return $query->orderByDesc('created_at')->orderBy('id')->paginate($perPage, ['*'], 'page', $page);
    }

    public function find(string $id): Customer
    {
        return Customer::query()->with('user')->whereKey($id)->first() ?? throw new NotFound('Customer not found.');
    }

    /**
     * The profile, the order statistics and, only for an actor who may see payments, the payment summary. Without
     * that permission the 'payment' key is absent rather than empty, so its absence says nothing about the customer.
     *
     * @return array<string, mixed>
     */
    public function detail(Customer $customer, bool $canViewPayments): array
    {
        $orders = Order::query()->where('customer_id', $customer->id);

        $detail = [
            'customer' => $customer,
            'isRegistered' => $customer->account_type->value === 'REGISTERED',
            'accountActive' => $customer->user?->is_active,
            'stats' => [
                'orders' => (clone $orders)->count(),
                'delivered' => (clone $orders)->where('order_status', 'DELIVERED')->count(),
                'cancelled' => (clone $orders)->where('order_status', 'CANCELLED')->count(),
                'returned' => (clone $orders)->where('order_status', 'RETURNED')->count(),
                'firstOrderAt' => (clone $orders)->min('created_at'),
                'lastOrderAt' => (clone $orders)->max('created_at'),
            ],
        ];

        if ($canViewPayments) {
            $detail['payment'] = [
                'bkashOrders' => (clone $orders)->where('payment_method', 'BKASH')->count(),
                'codOrders' => (clone $orders)->where('payment_method', 'COD')->count(),
                'paidAmount' => (string) ((clone $orders)->whereIn('payment_status', [PaymentStatus::PAID_VERIFIED->value, PaymentStatus::PAID_COLLECTED->value])->sum('total_amount') ?? 0),
                'rejectedPayments' => (clone $orders)->where('payment_status', PaymentStatus::REJECTED->value)->count(),
            ];
        }

        return $detail;
    }

    /** Every order under this customer record, guest orders included (they share the one row by phone). */
    public function orders(string $customerId, int $perPage, int $page): LengthAwarePaginator
    {
        return Order::query()
            ->leftJoin('shipments', 'shipments.order_id', '=', 'orders.id')
            ->select('orders.*')
            ->selectRaw("COALESCE(shipments.shipment_status, 'NOT_CREATED') as shipment_state")
            ->where('orders.customer_id', $customerId)
            ->orderByDesc('orders.created_at')->orderBy('orders.id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * @param  array<string, mixed>  $changes  only whitelisted keys (the Form Request guarantees it)
     *
     * @throws ValidationFailed when the division and district do not match the official list
     */
    public function update(string $id, User $actor, array $changes): Customer
    {
        $this->assertGeography($this->find($id), $changes);

        return DB::transaction(function () use ($id, $actor, $changes) {
            $customer = $this->find($id);

            $before = [];
            $after = [];
            foreach ($changes as $column => $value) {
                $current = $customer->getAttribute($column);
                $current = $current instanceof \BackedEnum ? $current->value : $current;
                if ((string) $current !== (string) $value) {
                    $before[$column] = $current;
                    $after[$column] = $value;
                }
            }
            if ($after === []) {
                return $customer;
            }

            $updated = $this->customers->adminCorrect($id, $after);

            $this->audit->append([
                'entity_type' => 'customer',
                'entity_id' => $id,
                'action' => 'customer_updated',
                'previous_value' => $before,
                'new_value' => $after,
                'actor_user_id' => $actor->id,
                'actor_type' => ActorType::USER,
            ]);

            return $updated ?? $customer;
        });
    }

    /** A changed division or district must still be a real pair from the official list. */
    private function assertGeography(Customer $customer, array $changes): void
    {
        if (! isset($changes['division']) && ! isset($changes['district'])) {
            return;
        }

        $division = $changes['division'] ?? $customer->division;
        $district = $changes['district'] ?? $customer->district;
        $divisionRow = GeoDivision::query()->where('name', $division)->first();
        $ok = $divisionRow !== null && GeoDistrict::query()->where('division_id', $divisionRow->id)->where('name', $district)->exists();

        if (! $ok) {
            throw new ValidationFailed('Choose a district that belongs to the division.', [['field' => 'district', 'message' => 'Choose a district that belongs to the division.']]);
        }
    }
}
