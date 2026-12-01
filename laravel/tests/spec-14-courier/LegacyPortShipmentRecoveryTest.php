<?php

use App\Enums\PaymentMethod as M;
use App\Enums\ShipmentStatus as S;
use App\Models\User;
use App\Services\Courier\CourierCallException;
use App\Services\Courier\Data\CourierShipmentResult;
use App\Services\Courier\ShipmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CourierHelpers;
use Tests\Support\OrderStateHelpers;
use Tests\Support\StaffHelpers;

/*
| Spec 14, step 24 port of legacy shipmentSafety cases that had no Pest twin (04-courier 4.11, migration 0026): how an
| outcome is classified and stored, what a recovery sweep does and does not touch, and a courier rejection that arrives
| after the sweep. Real routes, state machine and MySQL; the courier is the scriptable fake.
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class, CourierHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
    $this->fakeCouriers();
});

describe('outcome classification is stored and shown', function () {
    it('stores an unknown outcome for a timeout, flags the view, and offers Link parcel', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Could not be reached.');

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);

        expect((bool) $this->shipmentRow($order)->creation_outcome_unknown)->toBeTrue();
        $view = $this->getJson($this->shipUrl($order))->assertOk()->assertJsonPath('data.status', 'CREATION_FAILED')
            ->assertJsonPath('data.outcomeUnknown', true)->assertJsonPath('data.retryMayDuplicate', true)->json('data');
        expect($view['allowedActions'])->toContain('LINK_EXISTING_PARCEL');
    });

    it('stores a known outcome for a definite 4xx rejection, and retry then needs no confirmation', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Rejected.', 422);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);
        $this->fake->onCreate = null;

        expect((bool) $this->shipmentRow($order)->creation_outcome_unknown)->toBeFalse();
        $this->getJson($this->shipUrl($order))->assertJsonPath('data.outcomeUnknown', false)->assertJsonPath('data.retryMayDuplicate', false);
        $this->postJson($this->shipUrl($order, '/retry'))->assertOk();
    });

    it('stores an unknown outcome when the adapter throws something unexpected', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new RuntimeException('boom');

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);

        expect((bool) $this->shipmentRow($order)->creation_outcome_unknown)->toBeTrue();
    });
});

describe('what the recovery sweep touches', function () {
    it('moves only the shipment: the order and payment statuses stay put, with one SYSTEM history row', function () {
        $order = $this->shippableOrder(M::COD);
        $this->forceShipment($order, S::CREATING, ['courier' => 'FAKECO', 'creating_started_at' => now()->subMinutes(30)->format('Y-m-d H:i:s.u')]);
        $before = $this->statuses($order);

        $this->artisan('shipments:recover-stuck')->assertSuccessful();

        $after = $this->statuses($order);
        expect([$after['order'], $after['payment']])->toBe([$before['order'], $before['payment']])->and($after['shipment'])->toBe('CREATION_FAILED')
            ->and($this->shipmentRow($order)->last_error_courier)->toBe('FAKECO');
        $rows = DB::table('order_status_history')->where('order_id', $order->id)->where('previous_status', 'CREATING')->where('new_status', 'CREATION_FAILED')->get();
        expect($rows)->toHaveCount(1)->and($rows[0]->actor_type)->toBe('SYSTEM');
    });

    it('does not start a retry when it recovers a row on view', function () {
        $order = $this->shippableOrder(M::COD);
        $this->forceShipment($order, S::CREATING, ['courier' => 'FAKECO', 'creating_started_at' => now()->subMinutes(45)->format('Y-m-d H:i:s.u')]);

        $this->getJson($this->shipUrl($order))->assertJsonPath('data.retryMayDuplicate', true);

        expect($this->fake->created)->toBe([]);
    });

    it('lets a second create through the CREATING lock only as 409 while the row is fresh', function () {
        $order = $this->shippableOrder(M::COD);
        $this->forceShipment($order, S::CREATING, ['courier' => 'FAKECO', 'creating_started_at' => now()->subMinute()->format('Y-m-d H:i:s.u')]);

        $this->postJson($this->shipUrl($order, '/retry'), ['confirmNoExistingParcel' => true])->assertStatus(409)->assertJsonPath('error.code', 'SHIPMENT_CREATION_IN_PROGRESS');
    });

    it('replaces the unknown guess with a known outcome when the courier rejects after the sweep ran', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = function () use ($order) {
            app(ShipmentService::class)->recoverStuckCreations(50, 0);
            expect($this->statuses($order)['shipment'])->toBe('CREATION_FAILED');

            throw new CourierCallException('Delivery zone is not serviceable.', 422);
        };

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);

        $row = $this->shipmentRow($order);
        expect($row->shipment_status)->toBe('CREATION_FAILED')->and((bool) $row->creation_outcome_unknown)->toBeFalse()
            ->and($row->courier_error)->toBe('Delivery zone is not serviceable.');
    });

    it('marks the outcome known when a courier success arrives after the sweep ran', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = function () {
            app(ShipmentService::class)->recoverStuckCreations(50, 0);

            return new CourierShipmentResult('CN-LATE-2');
        };

        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        $row = $this->shipmentRow($order);
        expect($row->shipment_status)->toBe('CREATED')->and((bool) $row->creation_outcome_unknown)->toBeFalse()->and($row->courier_order_id)->toBe('CN-LATE-2')
            ->and($this->fake->created)->toHaveCount(1);
    });
});
