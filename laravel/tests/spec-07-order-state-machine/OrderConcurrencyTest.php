<?php

use App\Enums\OrderStatus as O;
use App\Enums\PaymentStatus as P;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\TransitionContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\OrderStateHelpers;

use function Tests\Support\race;

require_once __DIR__.'/../Support/race.php';

/*
| Spec 12 acceptance 11 and test 8: several real PHP processes, each with its own MySQL connection, confirm orders at
| the same moment. No RefreshDatabase (the workers cannot see its open transaction), so this file cleans up after
| itself.
*/

uses(OrderStateHelpers::class);

/** A closure for race(): confirms one order as the admin and reports what happened as a string. */
function confirmer(string $orderId, string $adminId): Closure
{
    return function () use ($orderId, $adminId) {
        $order = app(OrderStateMachine::class)->transitionOrderStatus($orderId, O::CONFIRMED, TransitionContext::user(User::query()->findOrFail($adminId)));

        return $order->order_status->value;
    };
}

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);
    $this->created = collect();
});

afterEach(function () {
    $ids = $this->created->pluck('order')->map->id;
    $variantIds = $this->created->pluck('variant')->map->id;
    $categoryIds = App\Models\Product::query()->whereIn('id', $this->created->pluck('variant')->map->product_id)->pluck('category_id')->filter();
    // Confirming an order writes these rows outside any rolled-back transaction; they must not leak into later tests.
    DB::table('meta_event_log')->whereIn('order_id', $ids)->delete();
    DB::table('audit_logs')->where(fn ($q) => $q->whereIn('entity_id', $ids)->orWhereIn('entity_id', $variantIds))->delete();
    DB::table('order_status_history')->whereIn('order_id', $ids)->delete();
    DB::table('shipments')->whereIn('order_id', $ids)->delete();
    DB::table('order_items')->whereIn('order_id', $ids)->delete();
    Order::query()->whereIn('id', $ids)->delete();
    $this->created->each(function ($row) {
        $productId = $row['variant']->product_id;
        $row['variant']->delete();
        App\Models\Product::query()->whereKey($productId)->delete();
        $row['order']->customer?->delete();
    });
    App\Models\Category::query()->whereIn('id', $categoryIds)->delete();
    DB::table('user_permissions')->where('user_id', $this->admin()->id)->delete();
    $this->admin()->delete();
});

it('lets one of two confirmations take the last unit, and the other fails with INSUFFICIENT_STOCK (acceptance 11)', function () {
    [$first, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 1, stock: 1);
    [$second, $spare] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 1, stock: 5);
    // Both orders compete for the same variant: point the second order's line at the first order's variant.
    DB::table('order_items')->where('order_id', $second->id)->update(['product_variant_id' => $variant->id, 'product_id' => $variant->product_id]);
    $this->created->push(['order' => $first, 'variant' => $variant], ['order' => $second, 'variant' => $spare]);

    $results = collect(race([confirmer($first->id, $this->admin()->id), confirmer($second->id, $this->admin()->id)]));

    expect($results->filter(fn ($r) => $r['ok']))->toHaveCount(1)
        ->and($results->filter(fn ($r) => ! $r['ok'])->pluck('code')->all())->toBe(['INSUFFICIENT_STOCK'])
        ->and((int) DB::table('product_variants')->where('id', $variant->id)->value('stock_quantity'))->toBe(0)
        ->and(Order::query()->whereIn('id', [$first->id, $second->id])->where('order_status', 'CONFIRMED')->count())->toBe(1);
})->group('serial');

it('applies two simultaneous confirmations of one order once, so the stock is taken once', function () {
    [$order, $variant] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED, quantity: 2, stock: 10);
    $this->created->push(['order' => $order, 'variant' => $variant]);

    $results = collect(race([confirmer($order->id, $this->admin()->id), confirmer($order->id, $this->admin()->id)]));

    expect($results->filter(fn ($r) => $r['ok']))->toHaveCount(1)
        ->and($results->filter(fn ($r) => ! $r['ok'])->pluck('code')->all())->toBe(['INVALID_TRANSITION'])
        ->and((int) DB::table('product_variants')->where('id', $variant->id)->value('stock_quantity'))->toBe(8)
        ->and(DB::table('order_status_history')->where('order_id', $order->id)->where('new_status', 'CONFIRMED')->count())->toBe(1);
})->group('serial');
