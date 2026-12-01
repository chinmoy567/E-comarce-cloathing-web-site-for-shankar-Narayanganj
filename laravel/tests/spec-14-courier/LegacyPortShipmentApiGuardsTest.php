<?php

use App\Enums\PaymentMethod as M;
use App\Enums\ShipmentStatus as S;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Courier\CourierCallException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\CourierHelpers;
use Tests\Support\OrderStateHelpers;
use Tests\Support\StaffHelpers;

/*
| Spec 14, step 24 port of legacy courierShipment.api guards that had no Pest twin: one named test per permission-to-route
| row (06 5.18; each is 403 FORBIDDEN with nothing changed, and succeeds once the permission is back), tampered-client
| fields (11 11.6, 04 4.2), the courier-config validation rows, order-id shape, and the status_changed_at stamp (0026).
| Real routes, PermissionService and MySQL; the courier is the scriptable fake.
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class, CourierHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
    $this->fakeCouriers();
});

/** A failed creation (definite 4xx rejection) at the fake courier. */
function failedShipment($test)
{
    return (function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Rejected.', 422);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);
        $this->fake->onCreate = null;

        return $order;
    })->call($test);
}

function signInAsDefaultManager($test): User
{
    return (function () {
        $manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
        $this->forgetGuards();
        $this->asStaff($manager);

        return $manager;
    })->call($test);
}

describe('each permission guards its own route (06 5.18; spec 14 test 15, acceptance 20)', function () {
    $cases = [
        'shipment.view blocks GET shipment' => ['shipment.view', 'fresh', 'get', ''],
        'shipment.view blocks GET shipment/requests' => ['shipment.view', 'fresh', 'get', '/requests'],
        'shipment.create blocks POST shipment' => ['shipment.create', 'fresh', 'post', ''],
        'courier.select blocks POST shipment' => ['courier.select', 'fresh', 'post', ''],
        'shipment.create blocks POST mark-shipped' => ['shipment.create', 'created', 'post', '/mark-shipped'],
        'shipment.retry blocks POST retry' => ['shipment.retry', 'failed', 'post', '/retry'],
        'shipment.courier.change blocks POST change-courier' => ['shipment.courier.change', 'failed', 'post', '/change-courier'],
        'courier.select blocks POST change-courier' => ['courier.select', 'failed', 'post', '/change-courier'],
        'courier.select blocks GET couriers' => ['courier.select', 'fresh', 'get', '@couriers'],
    ];

    it('%s: 403 FORBIDDEN with nothing changed, then 200 once the permission is back', function (string $key, string $setup, string $verb, string $suffix) {
        $order = match ($setup) {
            'fresh' => $this->shippableOrder(M::COD),
            'created' => $this->parcelOrder(S::CREATED),
            'failed' => failedShipment($this),
        };
        $url = $suffix === '@couriers' ? '/admin/couriers' : $this->shipUrl($order, $suffix);
        $body = in_array($suffix, ['', '/change-courier'], true) && $verb === 'post' ? ['courierCode' => $suffix === '' ? 'FAKECO' : 'FAKE2'] : [];
        $call = fn () => $verb === 'get' ? $this->getJson($url) : $this->postJson($url, $body);
        $before = $this->statuses($order)['shipment'];
        $createdBefore = count($this->fake->created);

        $manager = signInAsDefaultManager($this);
        $tier = DB::table('permissions')->where('key', $key)->value('manager_tier');
        DB::table('permissions')->where('key', $key)->update(['manager_tier' => 'NO']);
        app(PermissionService::class)->forget($manager->id);

        $call()->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        expect($this->statuses($order)['shipment'])->toBe($before)->and(count($this->fake->created))->toBe($createdBefore);

        DB::table('permissions')->where('key', $key)->update(['manager_tier' => $tier]);
        app(PermissionService::class)->forget($manager->id);
        $call()->assertOk();
    })->with($cases);

    it('does not let revoking shipment.retry block create or change-courier', function () {
        $failed = failedShipment($this);
        $manager = signInAsDefaultManager($this);
        DB::table('permissions')->where('key', 'shipment.retry')->update(['manager_tier' => 'NO']);
        app(PermissionService::class)->forget($manager->id);

        $this->postJson($this->shipUrl($failed, '/change-courier'), ['courierCode' => 'FAKE2'])->assertOk();
        $fresh = $this->shippableOrder(M::COD);
        $this->postJson($this->shipUrl($fresh), ['courierCode' => 'FAKECO'])->assertOk();
        $again = failedShipment($this);
        $this->postJson($this->shipUrl($again, '/retry'))->assertStatus(403);
    });

    it('answers %s with 401 and no session', function (string $verb, string $url) {
        $this->forgetGuards();
        $this->app['auth']->guard('admin')->logout();
        $nil = '00000000-0000-4000-8000-000000000000';

        $this->{$verb.'Json'}(str_replace('{id}', $nil, $url), [])->assertStatus(401);
    })->with([
        'GET couriers' => ['get', '/admin/couriers'],
        'GET shipment' => ['get', '/admin/orders/{id}/shipment'],
        'GET shipment/requests' => ['get', '/admin/orders/{id}/shipment/requests'],
        'POST shipment' => ['post', '/admin/orders/{id}/shipment'],
        'POST retry' => ['post', '/admin/orders/{id}/shipment/retry'],
        'POST change-courier' => ['post', '/admin/orders/{id}/shipment/change-courier'],
        'POST mark-shipped' => ['post', '/admin/orders/{id}/shipment/mark-shipped'],
        'GET courier-config' => ['get', '/admin/courier-config'],
        'PATCH courier-config' => ['patch', '/admin/courier-config/FAKECO'],
    ]);
});

describe('tampered clients (11 11.6, 04 4.2; acceptance 4)', function () {
    it('rejects a client-supplied :dataset on create and on change-courier with 400 and no courier call', function (array $extra) {
        $fresh = $this->shippableOrder(M::COD);
        $failed = failedShipment($this);
        $calls = count($this->fake->created);

        $this->postJson($this->shipUrl($fresh), ['courierCode' => 'FAKECO'] + $extra)->assertStatus(400);
        $this->postJson($this->shipUrl($failed, '/change-courier'), ['courierCode' => 'FAKE2'] + $extra)->assertStatus(400);

        expect(count($this->fake->created))->toBe($calls)
            ->and($this->statuses($fresh)['shipment'])->toBe('NOT_CREATED')
            ->and($this->statuses($failed)['shipment'])->toBe('CREATION_FAILED');
    })->with([
        'codAmount' => [['codAmount' => 1]],
        'orderAmount' => [['orderAmount' => 1]],
        'totalAmount' => [['totalAmount' => 1]],
        'weightGrams' => [['weightGrams' => 1]],
        'status' => [['status' => 'SHIPPED']],
        'shipment_status' => [['shipment_status' => 'SHIPPED']],
        'courierOrderId' => [['courierOrderId' => 'X']],
        'now' => [['now' => '2030-01-01T00:00:00Z']],
    ]);

    it('answers a malformed and an unknown order reference with 404, never 500', function () {
        $this->getJson('/admin/orders/not-a-real-order!/shipment')->assertStatus(404);
        $this->postJson('/admin/orders/00000000-0000-4000-8000-000000000000/shipment', ['courierCode' => 'FAKECO'])->assertStatus(404);
    });
});

describe('PATCH courier-config persists nothing when it refuses (spec 14 test 15)', function () {
    it('rejects :dataset with 400 and leaves the courier row exactly as it was', function (array $body) {
        $before = (array) DB::table('couriers')->where('code', 'FAKECO')->first();

        $this->patchJson('/admin/courier-config/FAKECO', $body)->assertStatus(400);

        expect((array) DB::table('couriers')->where('code', 'FAKECO')->first())->toBe($before);
    })->with([
        'an unknown top-level field' => [['adapterKey' => 'evil']],
        'a secret-looking config key' => [['config' => ['apiKey' => 'TEST-ONLY-SHOULD-NOT-STORE']]],
        'an undeclared config key' => [['config' => ['notDeclared' => 'x']]],
        'a config value of the wrong type' => [['config' => ['max_parcels' => 'many']]],
        'an http tracking template' => [['trackingUrlTemplate' => 'http://track.example.com/{trackingId}']],
        'a tracking template with no placeholder' => [['trackingUrlTemplate' => 'https://track.example.com/']],
        'a tracking template with two placeholders' => [['trackingUrlTemplate' => 'https://track.example.com/{trackingId}/{trackingId}']],
        'a negative display order' => [['displayOrder' => -1]],
        'a non-boolean isEnabled' => [['isEnabled' => 'yes']],
        'an empty body' => [[]],
    ]);
});

describe('shipment status stamp (migration 0026)', function () {
    it('stamps status_changed_at when creation moves the shipment', function () {
        $order = $this->shippableOrder(M::COD);
        DB::table('shipments')->where('order_id', $order->id)->update(['status_changed_at' => now()->subDays(9)->format('Y-m-d H:i:s.u')]);

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        $stamp = Carbon::parse($this->shipmentRow($order)->status_changed_at, 'UTC');
        expect($stamp->diffInSeconds(now(), true))->toBeLessThan(60);
    });
});
