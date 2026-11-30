<?php

use App\Contracts\CourierCancellationPort;
use App\Enums\OrderStatus as O;
use App\Enums\PaymentMethod as M;
use App\Enums\PaymentStatus as P;
use App\Enums\ShipmentStatus as S;
use App\Models\AuditLog;
use App\Models\Courier;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Courier\CourierCallException;
use App\Services\Courier\CourierRegistry;
use App\Services\Courier\CourierService;
use App\Services\Courier\Data\CancelResult;
use App\Services\Courier\ShipmentCourierCancellation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CourierHelpers;
use Tests\Support\OrderStateHelpers;
use Tests\Support\StaffHelpers;

/*
| The courier service layer, the Cancel Shipment port (07-order-state-machine 5.21.7), the courier settings (spec 14,
| courier.manage), the order-panel section, and "credentials never surface" (acceptance 16, test 16).
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class, CourierHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
    $this->fakeCouriers();
});

describe('the Cancel Shipment port (acceptance 14, 15, test 14)', function () {
    it('is the real implementation, registered with the state machine', function () {
        expect(app(CourierCancellationPort::class))->toBeInstanceOf(ShipmentCourierCancellation::class);
    });

    it('cancels the order when the courier cancels the parcel, calls it with that courier id, and audits it', function () {
        $order = $this->parcelOrder();

        $this->postJson('/admin/orders/'.$order->order_number.'/cancel', ['reason' => 'Customer asked'])->assertOk();

        expect($this->statuses($order)['order'])->toBe('CANCELLED')
            ->and(DB::table('shipments')->where('order_id', $order->id)->value('cancelled_with_courier_at'))->not->toBeNull();
        expect(collect(app(CourierRegistry::class)->get('fake')->cancelled))->toContain('CN-LIVE-1');
        expect(AuditLog::query()->where('action', 'shipment_cancelled_with_courier')->exists())->toBeTrue();
    });

    it('blocks the cancellation with COURIER_CANCELLATION_FAILED and the reason when the courier refuses, leaving the order unchanged', function () {
        $order = $this->parcelOrder();
        $this->fake->cancelResult = new CancelResult(false, 'Parcel is already out for delivery.');
        $before = $this->historyCount($order);

        $response = $this->postJson('/admin/orders/'.$order->order_number.'/cancel', ['reason' => 'x y'])->assertStatus(409)->assertJsonPath('error.code', 'COURIER_CANCELLATION_FAILED');

        expect($response->json('error.message'))->toContain('already out for delivery')
            ->and($this->statuses($order)['order'])->toBe('PROCESSING')
            ->and($this->historyCount($order))->toBe($before);
    });

    it('blocks the cancellation when the courier call itself fails', function () {
        $order = $this->parcelOrder();
        $this->fake->cancelFails = new CourierCallException('Could not be reached.');

        $this->postJson('/admin/orders/'.$order->order_number.'/cancel', ['reason' => 'x y'])->assertStatus(409)->assertJsonPath('error.code', 'COURIER_CANCELLATION_FAILED');

        expect($this->statuses($order)['order'])->toBe('PROCESSING');
    });

    it('blocks it, without ever calling the adapter, for a courier that cannot cancel (the seeded Pathao and Steadfast)', function (string $code, string $name) {
        $order = $this->parcelOrder(S::CREATED, $code);

        $response = $this->postJson('/admin/orders/'.$order->order_number.'/cancel', ['reason' => 'x y'])->assertStatus(409)->assertJsonPath('error.code', 'COURIER_CANCELLATION_FAILED');

        expect($response->json('error.message'))->toContain("{$name} does not support cancelling")->and($this->statuses($order)['order'])->toBe('PROCESSING');
    })->with([['PATHAO', 'Pathao'], ['STEADFAST', 'Steadfast']]);

    it('blocks cancellation while a creation is in flight rather than racing the provider call', function () {
        $order = $this->parcelOrder(S::CREATING);

        $this->postJson('/admin/orders/'.$order->order_number.'/cancel', ['reason' => 'x y'])->assertStatus(409)->assertJsonPath('error.code', 'COURIER_CANCELLATION_FAILED');
    });

    it('needs no courier at all when no parcel exists', function (S $state) {
        [$order] = $this->makeOrder(M::COD, O::CONFIRMED, P::PENDING_COLLECTION, $state);

        $this->postJson('/admin/orders/'.$order->order_number.'/cancel', ['reason' => 'x y'])->assertOk();

        expect($this->fake->cancelled)->toBe([]);
    })->with([S::NOT_CREATED, S::CREATION_FAILED]);
});

describe('the service layer (acceptance 19, test 12, 16, 17)', function () {
    it('replaces an unexpected exception with a generic message and an unknown outcome, never raw text', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new RuntimeException('SQLSTATE[HY000] sf-secret-VALUE leaked');

        $response = $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertStatus(502);

        $everything = json_encode([$response->json(), DB::table('shipments')->get(), DB::table('courier_requests')->get(), DB::table('audit_logs')->get(), DB::table('order_status_history')->get()]);
        expect($everything)->not->toContain('sf-secret-VALUE')->not->toContain('SQLSTATE');
    });

    it('records every call with operation, outcome and duration, and no name, phone or address', function () {
        $order = $this->shippableOrder(M::COD);
        $this->postJson($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertOk();

        $row = DB::table('courier_requests')->first();
        expect($row->operation)->toBe('CREATE')->and((bool) $row->succeeded)->toBeTrue()->and($row->duration_ms)->toBeInt();
        expect(json_encode($row))->not->toContain($order->full_name)->not->toContain($order->phone_number)->not->toContain($order->detailed_address);
    });

    it('resolves an adapter by key, and refuses a courier whose adapter is not registered', function () {
        DB::table('couriers')->insert(['code' => 'GHOST', 'name' => 'Ghost', 'adapter_key' => 'nobody', 'is_enabled' => true, 'supports_cancel' => true]);
        $order = $this->shippableOrder(M::COD);

        expect(app(CourierRegistry::class)->get('nobody'))->toBeNull();
        $this->postJson($this->shipUrl($order), ['courierCode' => 'GHOST'])->assertStatus(400)->assertJsonPath('error.code', 'COURIER_UNAVAILABLE');
        expect($this->shipmentRow($order)->shipment_status)->toBe('NOT_CREATED');
    });

    it('never assigns the order number to the courier id or the courier id to the order number (acceptance 21)', function () {
        $files = array_merge(glob(app_path('Services/Courier/*.php')), glob(app_path('Services/Courier/Adapters/*.php')));
        foreach ($files as $file) {
            expect(file_get_contents($file))->not->toMatch('/courier_order_id[\'"]?\s*=>\s*\$order->order_number/');
        }
    });
});

describe('courier settings (acceptance 20, test 15, 16)', function () {
    it('returns the exact CourierConfigView keys with a presence flag, never a credential value', function () {
        config(['services.pathao.client_secret' => 'csecret-VALUE', 'services.steadfast.secret_key' => null]);

        $response = $this->getJson('/admin/courier-config')->assertOk();
        $rows = collect($response->json('data'))->keyBy('code');

        expect(array_keys($rows['PATHAO']))->toEqualCanonicalizing(['code', 'name', 'isEnabled', 'displayOrder', 'trackingUrlTemplate', 'supportsCancel', 'supportsTracking', 'credentialsConfigured', 'config', 'configSchema'])
            ->and($rows['STEADFAST']['credentialsConfigured'])->toBeFalse();
        expect($response->getContent())->not->toContain('csecret-VALUE');
    });

    it('applies the allowed fields, merges non-secret settings, validates the link, and audits keys only', function () {
        $this->patchJson('/admin/courier-config/FAKECO', ['isEnabled' => false, 'displayOrder' => 5, 'trackingUrlTemplate' => 'https://t.example/{trackingId}', 'config' => ['default_zone' => 'Inner']])
            ->assertOk()->assertJsonPath('data.isEnabled', false)->assertJsonPath('data.displayOrder', 5)->assertJsonPath('data.config.default_zone', 'Inner');
        $this->patchJson('/admin/courier-config/FAKECO', ['config' => ['max_parcels' => 9]])->assertOk()
            ->assertJsonPath('data.config.default_zone', 'Inner')->assertJsonPath('data.config.max_parcels', 9);

        $log = AuditLog::query()->where('action', 'courier_config_update')->latest('id')->first();
        expect(json_encode($log->new_value))->toContain('configKeys')->not->toContain('Inner');
    });

    it('rejects an unknown setting, a wrong type, a bad tracking link, an empty body and unknown fields', function () {
        $this->patchJson('/admin/courier-config/FAKECO', ['config' => ['api_key' => 'sneaky']])->assertStatus(400)->assertJsonPath('error.details.0.field', 'config.api_key');
        $this->patchJson('/admin/courier-config/FAKECO', ['config' => ['max_parcels' => 'many']])->assertStatus(400);
        $this->patchJson('/admin/courier-config/FAKECO', ['trackingUrlTemplate' => 'http://t.example/{trackingId}'])->assertStatus(400);
        $this->patchJson('/admin/courier-config/FAKECO', ['trackingUrlTemplate' => 'https://t.example/none'])->assertStatus(400);
        $this->patchJson('/admin/courier-config/FAKECO', ['trackingUrlTemplate' => 'https://t.example/{trackingId}/{trackingId}'])->assertStatus(400);
        $this->patchJson('/admin/courier-config/FAKECO', [])->assertStatus(400);
        $this->patchJson('/admin/courier-config/FAKECO', ['isEnabled' => true, 'password' => 'x'])->assertStatus(400);
        expect(DB::table('couriers')->where('code', 'FAKECO')->value('config'))->toBe('{}');
    });

    it('answers an unknown courier with 404', function () {
        $this->patchJson('/admin/courier-config/NOSUCH', ['isEnabled' => false])->assertStatus(404);
    });

    it('renders the settings page with a configured or not-configured state and no credential field or value', function () {
        config(['services.pathao.client_secret' => 'csecret-VALUE', 'services.pathao.password' => 'pw-VALUE']);

        $html = $this->get('/admin/settings/couriers')->assertOk()->assertSee('Courier settings')->getContent();

        expect($html)->not->toContain('csecret-VALUE')->not->toContain('pw-VALUE')
            ->and(strtolower($html))->not->toMatch('/name="(?!_token"|csrf-token")[^"]*(secret|password|token|api_?key|client_?id)[^"]*"/');
        $this->get('/admin/settings/couriers')->assertSee('Not configured');
    });

    it('lets the settings page toggle a courier through a plain form post', function () {
        $this->patch('/admin/courier-config/FAKECO', ['isEnabled' => '0', 'displayOrder' => '12', 'trackingUrlTemplate' => ''])->assertRedirect();

        $row = DB::table('couriers')->where('code', 'FAKECO')->first();
        expect((bool) $row->is_enabled)->toBeFalse()->and($row->display_order)->toBe(12)->and($row->tracking_url_template)->toBeNull();
    });

    it('is hidden from a default Manager, in the menu and by the route', function () {
        $manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
        $this->forgetGuards();
        $this->asStaff($manager);

        $this->get('/admin/settings/couriers')->assertStatus(403);
        $this->get('/admin')->assertDontSee('/admin/settings/couriers');
        app(PermissionService::class)->grant($manager->id, 'courier.manage', $this->admin->id);
        $this->get('/admin')->assertSee('/admin/settings/couriers');
    });
});

describe('the order panel section (acceptance 22, 23)', function () {
    it('lists the couriers from the registry as radios, with no courier name written in the view source', function () {
        $order = $this->shippableOrder(M::COD);

        $html = $this->get('/admin/orders/'.$order->order_number)->assertOk()->assertSee('Create Shipment')->getContent();

        expect(substr_count($html, 'data-testid="courier-option"'))->toBe(4) // Pathao, Steadfast and the two fakes
            ->and($html)->toContain('value="FAKECO"')->toContain('Fake Express');
        $source = file_get_contents(resource_path('views/admin/orders/_shipment.blade.php'));
        expect(strtolower($source))->not->toContain('pathao')->not->toContain('steadfast');
    });

    it('shows the recorded error, the unchanged order and the ways out after a failure', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Pathao rejected the request: phone invalid.', 422);
        $this->post($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertRedirect('/admin/orders/'.$order->order_number);

        $this->get('/admin/orders/'.$order->order_number)->assertOk()
            ->assertSee('The shipment could not be created.')->assertSee('phone invalid')->assertSee('no payment or order change was made')
            ->assertSee('Retry shipment')->assertSee('Use a different courier')->assertSee('Link this parcel');
    });

    it('shows the parcel card, the tracking link and Mark as shipped once created', function () {
        $order = $this->shippableOrder(M::COD);
        DB::table('couriers')->where('code', 'FAKECO')->update(['tracking_url_template' => 'https://t.example/{trackingId}']);
        $this->post($this->shipUrl($order), ['courierCode' => 'FAKECO'])->assertRedirect();

        $this->get('/admin/orders/'.$order->order_number)->assertOk()
            ->assertSee('CN000001')->assertSee('Track on Fake Express', false)->assertSee('Mark as shipped')->assertDontSee('Create Shipment');
    });

    it('shows no create control for an order that is not ready, and says why', function () {
        [$order] = $this->makeOrder(M::BKASH, O::CONFIRMED, P::PENDING_VERIFICATION);

        $this->get('/admin/orders/'.$order->order_number)->assertOk()->assertDontSee('Create Shipment')->assertSee('payment must be verified');
    });

    it('shows a plain message for an order that is not Confirmed yet', function () {
        [$order] = $this->makeOrder(M::COD, O::COD_VERIFICATION_PENDING, P::PENDING_COLLECTION);

        $this->get('/admin/orders/'.$order->order_number)->assertOk()->assertDontSee('Create Shipment')->assertSee('once the order is Confirmed');
    });

    it('shows the creating state with a refresh link and no controls that could start a second creation', function () {
        $order = $this->shippableOrder(M::COD);
        $this->forceShipment($order, S::CREATING, ['courier' => 'FAKECO', 'creating_started_at' => now()->format('Y-m-d H:i:s.u')]);

        $this->get('/admin/orders/'.$order->order_number)->assertOk()->assertSee('Creating shipment')->assertSee('Refresh')->assertDontSee('Create Shipment')->assertDontSee('Retry shipment');
    });

    it('hides the section from someone without shipment.view', function () {
        $manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
        DB::table('permissions')->where('key', 'shipment.view')->update(['manager_tier' => 'NO']);
        $this->forgetGuards();
        $this->asStaff($manager);
        $order = $this->shippableOrder(M::COD);

        $this->get('/admin/orders/'.$order->order_number)->assertOk()->assertDontSee('data-slot="shipment"', false);
        $this->getJson($this->shipUrl($order))->assertStatus(403);
    });

    it('shows the warning on a retry that may duplicate, and the confirmation checkbox, only when the outcome is unknown', function () {
        $order = $this->shippableOrder(M::COD);
        $this->fake->onCreate = fn () => throw new CourierCallException('Could not be reached.');
        $this->post($this->shipUrl($order), ['courierCode' => 'FAKECO']);

        $this->get('/admin/orders/'.$order->order_number)->assertSee('may already exist')->assertSee('confirmNoExistingParcel', false)->assertSee('cannot be searched by order number');
    });
});

describe('credentials never surface (acceptance 16)', function () {
    it('has no courier credential variable in any view, script or built asset', function () {
        $needles = ['PATHAO_CLIENT_SECRET', 'PATHAO_PASSWORD', 'PATHAO_CLIENT_ID', 'STEADFAST_API_KEY', 'STEADFAST_SECRET_KEY', 'STEADFAST_WEBHOOK_TOKEN', 'services.pathao', 'services.steadfast'];
        $dirs = [resource_path(), public_path('build')];

        foreach ($dirs as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
                $text = file_get_contents($file->getPathname());
                foreach ($needles as $needle) {
                    expect($text)->not->toContain($needle);
                }
            }
        }
    });

    it('reads courier credentials only inside the adapters and config', function () {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            if (str_contains($path, 'Services/Courier/Adapters/')) {
                continue;
            }
            expect(file_get_contents($file->getPathname()))->not->toMatch('/services\.(pathao|steadfast)\.(client_secret|password|api_key|secret_key|client_id|username|webhook_token)/');
        }
    });
});
