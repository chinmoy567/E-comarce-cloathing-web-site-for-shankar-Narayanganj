<?php

use App\Enums\ShipmentStatus;
use App\Models\Order;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RawSql;

/*
| Spec 23 tests required #3: shipments.status_sequence is a stored generated
| column (replacing the PostgreSQL trigger) and yields the §4.4 ordinal for every
| status. ShipmentStatus::ordinal() must agree, because spec 15 compares the two.
*/

uses(RefreshDatabase::class);

const SPEC_23_ORDINALS = [
    'NOT_CREATED' => 0, 'CREATING' => 1, 'CREATION_FAILED' => 1, 'CREATED' => 2, 'SHIPPED' => 3,
    'IN_TRANSIT' => 4, 'OUT_FOR_DELIVERY' => 5, 'DELIVERY_FAILED' => 5, 'DELIVERED' => 6, 'RETURNED' => 6,
];

it('stores the §4.4 ordinal for every shipment status', function (string $status, int $ordinal) {
    $id = RawSql::insertRow('shipments', ['order_id' => Order::factory()->create()->id, 'shipment_status' => $status]);

    expect((int) DB::table('shipments')->where('id', $id)->value('status_sequence'))->toBe($ordinal)
        ->and(ShipmentStatus::from($status)->ordinal())->toBe($ordinal);
})->with(fn () => array_map(null, array_keys(SPEC_23_ORDINALS), array_values(SPEC_23_ORDINALS)));

it('covers every ShipmentStatus case', function () {
    expect(array_map(fn ($c) => $c->value, ShipmentStatus::cases()))->toEqualCanonicalizing(array_keys(SPEC_23_ORDINALS));
});

it('cannot be written directly', function () {
    $order = Order::factory()->create();

    expect(fn () => DB::table('shipments')->insert(['id' => (string) Str::uuid(), 'order_id' => $order->id, 'status_sequence' => 6]))
        ->toThrow(QueryException::class, 'generated column');
});
