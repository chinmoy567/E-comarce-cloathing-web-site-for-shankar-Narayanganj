<?php

use App\Enums\OrderStatus as O;
use App\Enums\PaymentStatus as P;
use App\Models\MetaEventLog;
use App\Models\MetaPixel;
use App\Models\User;
use App\Services\Auth\StaffSessions;
use App\Services\Meta\MetaCapiClient;
use App\Services\Meta\MetaUserData;
use App\Services\Orders\CustomerOrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\TransitionContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\MetaHelpers;
use Tests\Support\OrderStateHelpers;

/*
| Spec 18, step 24 port of legacy cases that had no Pest twin: analyticsIngestion.api/.schema (validation edges),
| metaPixels.api (validation, delete, enable/disable, write-only token), metaCapi.send (graph version, blank test code)
| and metaCapi.fanout (token never logged, a pixel added after a Purchase still gets its own slot).
| Real MySQL; Meta is Http::fake only.
*/

uses(RefreshDatabase::class, MetaHelpers::class, OrderStateHelpers::class);

beforeEach(fn () => $this->metaSetup());

function ingest(array $over = []): array
{
    return array_replace_recursive([
        'eventName' => 'AddToCart', 'eventId' => '3f2b8c1e-1d4a-4b6e-9c11-0a1b2c3d4e5f',
        'eventSourceUrl' => 'https://frabrilike.com/product/x', 'payload' => [],
    ], $over);
}

function pixelToken(): string
{
    return 'EAAB-test-token-1234567890-abcdefghij-SECRET';
}

function pageViewPayload(string $id = 'e1'): array
{
    return ['event_name' => 'PageView', 'event_id' => $id, 'event_time' => 1_700_000_000];
}

describe('ingestion validation', function () {
    it('accepts a Search event with a search string and forwards it', function () {
        $this->fakeMeta();
        $this->savePixel();

        $this->postJson('/api/analytics/event', ingest(['eventName' => 'Search', 'payload' => ['searchString' => 'blue shirt']]))->assertStatus(202);

        expect($this->sentEvent()['custom_data']['search_string'])->toBe('blue shirt');
    });

    it('rejects an unknown top-level field such as a plaintext email (6.5)', function () {
        $this->fakeMeta();
        $this->savePixel();

        $this->postJson('/api/analytics/event', ingest() + ['email' => 'a@example.com'])->assertStatus(400);
        expect($this->metaRequests())->toBe([]);
    });

    it('rejects a client value inside the payload', function () {
        $this->fakeMeta();
        $this->savePixel();

        $this->postJson('/api/analytics/event', ingest(['payload' => ['value' => 1]]))->assertStatus(400);
        expect($this->metaRequests())->toBe([]);
    });

    it('rejects a non-UUID and a missing eventId', function () {
        $this->postJson('/api/analytics/event', ingest(['eventId' => 'x']))->assertStatus(400);
        $body = ingest();
        unset($body['eventId']);
        $this->postJson('/api/analytics/event', $body)->assertStatus(400);
    });

    it('rejects a non-http(s) eventSourceUrl', function () {
        $this->postJson('/api/analytics/event', ingest(['eventSourceUrl' => 'javascript:alert(1)']))->assertStatus(400);
    });

    it('rejects an oversized searchString and an oversized contentIds list', function () {
        $this->postJson('/api/analytics/event', ingest(['eventName' => 'Search', 'payload' => ['searchString' => str_repeat('a', 201)]]))->assertStatus(400);
        $this->postJson('/api/analytics/event', ingest(['payload' => ['contentIds' => array_map(fn ($i) => "id-$i", range(1, 51))]]))->assertStatus(400);
    });

    it('rejects a fractional quantity and a malformed fbp', function () {
        $this->postJson('/api/analytics/event', ingest(['payload' => ['contents' => [['id' => 'v1', 'quantity' => 1.5]]]]))->assertStatus(400);
        $this->postJson('/api/analytics/event', ingest() + ['fbp' => 'not-a-cookie'])->assertStatus(400);
    });

    it('accepts well-formed fbp and fbc beside the contents', function () {
        $this->fakeMeta();
        $this->savePixel();

        $this->postJson('/api/analytics/event', ingest(['payload' => ['contents' => [['id' => 'v1', 'quantity' => 2]]]]) + ['fbp' => 'fb.1.1700000000.123456', 'fbc' => 'fb.1.1700000000.AbC_d-1'])
            ->assertStatus(202);
    });

    it('answers malformed JSON with a client error, not 500', function () {
        $status = $this->call('POST', '/api/analytics/event', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{bad')->getStatusCode();

        expect($status)->toBeGreaterThanOrEqual(400)->toBeLessThan(500);
    });

    it('never blocks the customer when the Meta send fails (6.8)', function () {
        $this->fakeMeta(Http::response('down', 500));
        $this->savePixel();

        $this->postJson('/api/analytics/event', ingest(['eventName' => 'PageView']))->assertStatus(202);
        expect(MetaEventLog::query()->sole()->status->value)->toBe('FAILED');
    });
});

describe('CAPI client edges', function () {
    it('honours the configured Graph API version', function () {
        $this->fakeMeta();
        $this->savePixel();
        config(['services.meta.graph_version' => 'v27.0']);

        app(MetaCapiClient::class)->sendEvent(pageViewPayload(), MetaUserData::from(ip: '203.0.113.9'));

        expect($this->metaRequests()[0]->url())->toContain('/v27.0/');
    });

    it('omits test_event_code when none is saved, and keeps it out of the event object', function () {
        $this->fakeMeta();
        $this->savePixel('111111111111111', ['test_event_code' => null]);
        $this->savePixel('222222222222222', ['test_event_code' => 'TEST12345']);

        app(MetaCapiClient::class)->sendEvent(pageViewPayload(), MetaUserData::from(ip: '203.0.113.9'));

        $byPixel = collect($this->metaRequests())->mapWithKeys(fn ($r) => [str_contains($r->url(), '/111111111111111/') ? 'blank' : 'set' => $r->data()]);
        expect($byPixel['blank'])->not->toHaveKey('test_event_code')
            ->and($byPixel['set']['test_event_code'])->toBe('TEST12345')
            ->and($byPixel['set']['data'][0])->not->toHaveKey('test_event_code');
    });

    it('never writes a token to the logs or the event log, even when the error text carries it', function () {
        Log::spy();
        $this->fakeMeta(Http::response('bad token '.self::TOKEN, 400));
        $this->savePixel();

        app(MetaCapiClient::class)->sendEvent(pageViewPayload(), MetaUserData::from(ip: '203.0.113.9'));

        Log::shouldHaveReceived('error')->atLeast()->once();
        Log::shouldNotHaveReceived('error', [Mockery::any(), Mockery::on(fn ($ctx) => str_contains(json_encode($ctx), self::TOKEN))]);
        expect(json_encode(MetaEventLog::query()->get()))->not->toContain(self::TOKEN);
    });

    it('Purchase: a pixel added later gets its own slot while the first pixel is skipped', function () {
        $this->fakeMeta();
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);
        $this->savePixel('111111111111111');
        $payload = ['event_name' => 'Purchase', 'event_id' => 'purchase:AB1', 'event_time' => 1_700_000_000];
        $user = MetaUserData::from(ip: '203.0.113.9');

        app(MetaCapiClient::class)->sendEvent($payload, $user, $order->id, '100.00', true);
        $this->savePixel('222222222222222');
        app(MetaCapiClient::class)->sendEvent($payload, $user, $order->id, '100.00', true);

        expect(MetaEventLog::query()->where('event_name', 'Purchase')->pluck('pixel_id')->sort()->values()->all())->toBe(['111111111111111', '222222222222222'])
            ->and($this->metaRequests())->toHaveCount(2);
    });
});

describe('admin Meta Tracking validation and lifecycle', function () {
    function asPixelAdmin($test)
    {
        $admin = User::factory()->admin()->create(['must_change_password' => false]);

        return $test->actingAs($admin, 'admin')->withSession([StaffSessions::LOGIN_AT_KEY => now()->getTimestamp()]);
    }

    function validPixel(array $over = []): array
    {
        return $over + ['label' => 'Main store', 'pixelId' => '4447139902205834', 'accessToken' => pixelToken(), 'testEventCode' => 'TEST1', 'isEnabled' => '1'];
    }

    it('redirects an anonymous visitor and refuses a Manager on every route (login redirect, then 403)', function () {
        $id = '00000000-0000-4000-8000-000000000000';
        $manager = User::factory()->create(['must_change_password' => false]);
        $routes = [['get', '/admin/settings/meta-tracking'], ['post', '/admin/settings/meta-tracking'], ['patch', "/admin/settings/meta-tracking/$id"],
            ['delete', "/admin/settings/meta-tracking/$id"], ['post', "/admin/settings/meta-tracking/$id/test-event"]];

        foreach ($routes as [$method, $url]) {
            $this->{$method}($url, $method === 'get' ? [] : validPixel())->assertRedirect('https://frabrilike.com/admin/login');
        }
        $this->actingAs($manager, 'admin')->withSession([StaffSessions::LOGIN_AT_KEY => now()->getTimestamp()]);
        foreach ($routes as [$method, $url]) {
            $this->{$method}($url, $method === 'get' ? [] : validPixel())->assertForbidden();
        }
        expect(MetaPixel::query()->count())->toBe(0);
    });

    it('rejects an invalid pixel form (:dataset) and never echoes the token', function (array $over) {
        $res = asPixelAdmin($this)->postJson('/admin/settings/meta-tracking', $over + validPixel());

        expect($res->getStatusCode())->toBe(400)
            ->and($res->getContent())->not->toContain(pixelToken())
            ->and(MetaPixel::query()->count())->toBe(0);
    })->with([
        'a non-numeric pixel id' => [['pixelId' => 'abc123']],
        'a too-short pixel id' => [['pixelId' => '123']],
        'an empty label' => [['label' => '']],
        'an over-long label' => [['label' => str_repeat('x', 81)]],
        'a short token' => [['accessToken' => 'short']],
        'a token with spaces' => [['accessToken' => 'EAAB-test-token-1234567890-abcdefghij with spaces']],
        'a bad test event code' => [['testEventCode' => 'bad code!']],
        'an unknown field' => [['extra' => 'field']],
    ]);

    it('creates, disables, enables and deletes a pixel; the token stays write-only and is audited without it', function () {
        $created = asPixelAdmin($this)->postJson('/admin/settings/meta-tracking', validPixel());
        expect($created->getStatusCode())->toBeIn([200, 201])->and($created->getContent())->not->toContain(pixelToken());

        $pixel = MetaPixel::query()->sole();
        expect(DB::table('meta_pixels')->value('access_token_ciphertext'))->not->toBe(pixelToken())
            ->and($pixel->is_enabled)->toBeTrue();

        asPixelAdmin($this)->patchJson("/admin/settings/meta-tracking/{$pixel->id}", ['isEnabled' => false])->assertSuccessful();
        expect($pixel->refresh()->is_enabled)->toBeFalse()->and($pixel->access_token_ciphertext)->toBe(pixelToken());

        asPixelAdmin($this)->patchJson("/admin/settings/meta-tracking/{$pixel->id}", ['isEnabled' => true])->assertSuccessful();
        expect($pixel->refresh()->is_enabled)->toBeTrue();

        asPixelAdmin($this)->deleteJson("/admin/settings/meta-tracking/{$pixel->id}")->assertSuccessful();
        expect(MetaPixel::query()->count())->toBe(0)
            ->and(json_encode(DB::table('audit_logs')->get()))->not->toContain(pixelToken());
    });

    it('refuses a duplicate pixel id on create', function () {
        $this->savePixel('4447139902205834');

        $res = asPixelAdmin($this)->postJson('/admin/settings/meta-tracking', validPixel());

        expect($res->getStatusCode())->toBeIn([400, 409, 422])->and(MetaPixel::query()->count())->toBe(1);
    });
});

describe('the customer-facing Purchase id after a later cancellation', function () {
    it('stays non-null once the order has reached CONFIRMED (spec 18: the Purchase stands; the legacy null-on-cancel rule was dropped)', function () {
        $this->fakeMeta();
        [$order] = $this->makeOrder(order: O::PENDING_CONFIRMATION, payment: P::PAID_VERIFIED);
        $order->customer->forceFill(['phone_number' => $order->phone_number])->save();
        $admin = User::factory()->admin()->create();
        $machine = app(OrderStateMachine::class);
        $machine->transitionOrderStatus($order->id, O::CONFIRMED, TransitionContext::user($admin, null, []));
        $machine->transitionOrderStatus($order->id, O::PROCESSING, $this->asAdmin());
        $machine->transitionOrderStatus($order->id, O::CANCELLED, $this->asAdmin('customer asked'));

        $view = app(CustomerOrderService::class)->guestLookup($order->order_number, $order->phone_number);

        expect($view['purchaseEventId'])->toBe('purchase:'.$order->order_number);
    });
});
