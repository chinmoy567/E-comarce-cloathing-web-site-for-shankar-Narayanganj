<?php

use App\Models\AuditLog;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Catalogue\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Port of legacy spec-05-catalogue/inventory.service.test.ts (spec 05 acceptance 8, 9, 11, 12;
| tests 2, 3, 4, 13). The concurrent cases live in InventoryConcurrencyTest (separate processes).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->inventory = app(InventoryService::class);
    $this->actor = User::factory()->admin()->create();
});

function stockOf(ProductVariant $variant): int
{
    return (int) DB::table('product_variants')->where('id', $variant->id)->value('stock_quantity');
}

it('decrements and leaves the remainder (acceptance 8)', function () {
    $variant = ProductVariant::factory()->create(['stock_quantity' => 5]);

    $result = DB::transaction(fn () => $this->inventory->decrementStock([['variant_id' => $variant->id, 'quantity' => 3]], 'order-1', $this->actor->id));

    expect($result->isOk())->toBeTrue()->and(stockOf($variant))->toBe(2);
});

it('reports the shortfall and leaves stock unchanged (acceptance 9, test 2)', function () {
    $variant = ProductVariant::factory()->create(['stock_quantity' => 2]);

    $result = DB::transaction(fn () => $this->inventory->decrementStock([['variant_id' => $variant->id, 'quantity' => 3]], 'order-1', $this->actor->id));

    expect($result->isOk())->toBeFalse()
        ->and($result->insufficient)->toBe([['variant_id' => $variant->id, 'available' => 2, 'requested' => 3]])
        ->and(stockOf($variant))->toBe(2)
        ->and(AuditLog::query()->where('entity_id', $variant->id)->count())->toBe(0);
});

it('reports a variant that does not exist as 0 available', function () {
    $missing = (string) Str::uuid();

    $result = DB::transaction(fn () => $this->inventory->decrementStock([['variant_id' => $missing, 'quantity' => 1]], 'order-1', null));

    expect($result->insufficient)->toBe([['variant_id' => $missing, 'available' => 0, 'requested' => 1]]);
});

it('leaves both variants unchanged when a short multi-line decrement is rolled back (acceptance 11, test 3)', function () {
    $a = ProductVariant::factory()->create(['stock_quantity' => 10]);
    $b = ProductVariant::factory()->create(['stock_quantity' => 1]);

    // The caller rolls back to a savepoint when the result is short: what spec 12 does.
    $result = null;
    DB::beginTransaction();
    $result = $this->inventory->decrementStock([
        ['variant_id' => $a->id, 'quantity' => 4],
        ['variant_id' => $b->id, 'quantity' => 2],
    ], 'order-1', $this->actor->id);
    if (! $result->isOk()) {
        DB::rollBack();
    } else {
        DB::commit();
    }

    expect($result->isOk())->toBeFalse()
        ->and(stockOf($a))->toBe(10)->and(stockOf($b))->toBe(1)
        ->and(AuditLog::query()->whereIn('entity_id', [$a->id, $b->id])->count())->toBe(0);
});

it('adds duplicate lines for one variant together before checking stock', function () {
    $variant = ProductVariant::factory()->create(['stock_quantity' => 3]);

    $result = DB::transaction(fn () => $this->inventory->decrementStock([
        ['variant_id' => $variant->id, 'quantity' => 2],
        ['variant_id' => $variant->id, 'quantity' => 2],
    ], 'order-1', null));

    expect($result->insufficient)->toHaveCount(1)->and($result->insufficient[0]['requested'])->toBe(4);
});

it('restores exactly what was taken and audits previous and new values (acceptance 12, tests 4 and 13)', function () {
    $variant = ProductVariant::factory()->create(['stock_quantity' => 8]);

    DB::transaction(function () use ($variant) {
        $this->inventory->decrementStock([['variant_id' => $variant->id, 'quantity' => 3]], 'order-9', $this->actor->id);
        $this->inventory->restoreStock([['variant_id' => $variant->id, 'quantity' => 3]], 'order-9', 'order cancelled', $this->actor->id);
    });

    $restore = AuditLog::query()->where('entity_id', $variant->id)->where('action', 'stock_restore')->firstOrFail();
    expect(stockOf($variant))->toBe(8)
        ->and($restore->previous_value)->toBe(['stock_quantity' => 5])
        ->and($restore->new_value)->toEqualCanonicalizing(['stock_quantity' => 8, 'order_id' => 'order-9'])
        ->and($restore->reason)->toBe('order cancelled')
        ->and($restore->actor_user_id)->toBe($this->actor->id);
    expect(AuditLog::query()->where('entity_id', $variant->id)->where('action', 'stock_decrement')->count())->toBe(1);
});

it('records a SYSTEM actor when no user is given', function () {
    $variant = ProductVariant::factory()->create(['stock_quantity' => 2]);

    DB::transaction(fn () => $this->inventory->decrementStock([['variant_id' => $variant->id, 'quantity' => 1]], 'o', null));

    expect(AuditLog::query()->where('entity_id', $variant->id)->firstOrFail()->actor_type->value)->toBe('SYSTEM');
});

it('adjusts stock with a reason and audits it (test 13)', function () {
    $variant = ProductVariant::factory()->create(['stock_quantity' => 4]);

    $result = $this->inventory->adjustStock($variant->id, 12, 'Recount after delivery', $this->actor->id);

    $row = AuditLog::query()->where('entity_id', $variant->id)->where('action', 'stock_adjust')->firstOrFail();
    expect($result)->toBe(['previous' => 4, 'current' => 12])
        ->and(stockOf($variant))->toBe(12)
        ->and($row->previous_value)->toBe(['stock_quantity' => 4])
        ->and($row->new_value)->toBe(['stock_quantity' => 12])
        ->and($row->reason)->toBe('Recount after delivery')
        ->and($row->actor_user_id)->toBe($this->actor->id);
});

it('returns null when adjusting a variant that does not exist', function () {
    expect($this->inventory->adjustStock((string) Str::uuid(), 1, 'x', $this->actor->id))->toBeNull();
});
