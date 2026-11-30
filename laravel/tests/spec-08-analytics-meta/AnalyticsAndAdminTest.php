<?php

use App\Models\MetaEventLog;
use App\Models\MetaPixel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CartHelpers;
use Tests\Support\MetaHelpers;

/*
| Spec 18: browser event ingestion (6.3, 6.4, 8.31), the admin Meta Tracking page (6.7) and the pixel loader (6.1, 13.16).
*/

uses(RefreshDatabase::class, MetaHelpers::class, CartHelpers::class);

beforeEach(fn () => $this->metaSetup());

function metaEvent(array $over = []): array
{
    return array_replace_recursive([
        'eventName' => 'AddToCart', 'eventId' => '3f2b8c1e-1d4a-4b6e-9c11-0a1b2c3d4e5f',
        'eventSourceUrl' => 'https://frabrilike.com/product/x', 'payload' => [],
    ], $over);
}

describe('POST /api/analytics/event', function () {
    it('answers 202, queues the send and forwards the browser event_id (acceptance 1, 2)', function () {
        $this->fakeMeta();
        $this->savePixel();

        $this->postJson('/api/analytics/event', metaEvent(['eventName' => 'PageView']))->assertStatus(202);

        expect($this->sentEvent()['event_id'])->toBe('3f2b8c1e-1d4a-4b6e-9c11-0a1b2c3d4e5f')
            ->and($this->sentEvent()['event_name'])->toBe('PageView');
    });

    it('refuses Purchase and any client value (acceptance 12, 13)', function () {
        $this->fakeMeta();
        $this->savePixel();

        $this->postJson('/api/analytics/event', metaEvent(['eventName' => 'Purchase']))->assertStatus(400);
        $this->postJson('/api/analytics/event', metaEvent() + ['value' => 1])->assertStatus(400);
        $this->postJson('/api/analytics/event', metaEvent(['payload' => ['contents' => [['id' => 'x', 'quantity' => 1, 'item_price' => 1]]]]))->assertStatus(400);
        $this->postJson('/api/analytics/event', metaEvent(['eventName' => 'CouponApplied']))->assertStatus(400);
        expect($this->metaRequests())->toBe([]);
    });

    it('prices the ids on the server (test 7)', function () {
        $this->fakeMeta();
        $this->savePixel();
        $variant = ProductVariant::factory()->create(['price' => '250.00']);

        $this->postJson('/api/analytics/event', metaEvent(['payload' => ['contents' => [['id' => $variant->id, 'quantity' => 3]]]]))->assertStatus(202);

        $custom = $this->sentEvent()['custom_data'];
        expect($custom['value'])->toBe(750.0)->and($custom['currency'])->toBe('BDT')->and($custom['contents'][0]['item_price'])->toBe(250.0);
    });

    it('reads Meta cookies from the first-party request', function () {
        $this->fakeMeta();
        $this->savePixel();

        $this->withUnencryptedCookies(['_fbp' => 'fb.1.1700000000.123'])->withCredentials()->postJson('/api/analytics/event', metaEvent(['eventName' => 'PageView']))->assertStatus(202);

        expect($this->sentEvent()['user_data']['fbp'])->toBe('fb.1.1700000000.123');
    });
});

describe('admin Meta Tracking', function () {
    function metaAdmin(): User
    {
        return User::factory()->admin()->create(['must_change_password' => false]);
    }

    it('is refused to a Manager without system.configure (403)', function () {
        $manager = User::factory()->create(['must_change_password' => false]);

        $this->actingAs($manager, 'admin')->withSession([App\Services\Auth\StaffSessions::LOGIN_AT_KEY => now()->getTimestamp()])->get('/admin/settings/meta-tracking')->assertForbidden();
        $this->actingAs($manager, 'admin')->withSession([App\Services\Auth\StaffSessions::LOGIN_AT_KEY => now()->getTimestamp()])->post('/admin/settings/meta-tracking', [])->assertForbidden();
    });

    it('stores the token encrypted, never shows it, and audits without it', function () {
        $admin = metaAdmin();

        $this->actingAs($admin, 'admin')->withSession([App\Services\Auth\StaffSessions::LOGIN_AT_KEY => now()->getTimestamp()])->post('/admin/settings/meta-tracking', [
            'label' => 'Main', 'pixelId' => '123456789012345', 'accessToken' => self::TOKEN, 'testEventCode' => 'TEST1', 'isEnabled' => '1',
        ])->assertRedirect();

        $raw = DB::table('meta_pixels')->value('access_token_ciphertext');
        expect($raw)->not->toBe(self::TOKEN)->and(MetaPixel::query()->first()->access_token_ciphertext)->toBe(self::TOKEN);

        $page = $this->actingAs($admin, 'admin')->withSession([App\Services\Auth\StaffSessions::LOGIN_AT_KEY => now()->getTimestamp()])->get('/admin/settings/meta-tracking')->assertOk()->assertSee('123456789012345');
        expect($page->getContent())->not->toContain(self::TOKEN);
        expect(json_encode(DB::table('audit_logs')->get()))->not->toContain(self::TOKEN);
    });

    it('keeps the saved token when an update leaves it empty, and rejects a duplicate pixel id', function () {
        $admin = metaAdmin();
        $pixel = $this->savePixel('123456789012345');
        $this->savePixel('999999999999999');

        $this->actingAs($admin, 'admin')->withSession([App\Services\Auth\StaffSessions::LOGIN_AT_KEY => now()->getTimestamp()])->patch('/admin/settings/meta-tracking/'.$pixel->id, ['label' => 'Renamed', 'accessToken' => ''])->assertRedirect();
        expect($pixel->refresh()->label)->toBe('Renamed')->and($pixel->access_token_ciphertext)->toBe(self::TOKEN);

        $this->actingAs($admin, 'admin')->withSession([App\Services\Auth\StaffSessions::LOGIN_AT_KEY => now()->getTimestamp()])->patch('/admin/settings/meta-tracking/'.$pixel->id, ['pixelId' => '999999999999999'])->assertSessionHasErrors();
    });

    it('sends a test event to one pixel and records it', function () {
        $this->fakeMeta();
        $pixel = $this->savePixel('123456789012345', ['test_event_code' => 'TEST1']);

        $this->actingAs(metaAdmin(), 'admin')->withSession([App\Services\Auth\StaffSessions::LOGIN_AT_KEY => now()->getTimestamp()])->post('/admin/settings/meta-tracking/'.$pixel->id.'/test-event')->assertSessionHas('status');

        expect($this->metaRequests())->toHaveCount(1)->and($this->metaRequests()[0]->data()['test_event_code'])->toBe('TEST1')
            ->and(MetaEventLog::query()->sole()->pixel_id)->toBe('123456789012345');
    });
});

describe('pixel loader', function () {
    it('loads the Pixel and the event names on the storefront, with no token, and not in the back office', function () {
        $this->savePixel('123456789012345');

        $home = $this->get('/')->assertOk();
        expect($home->getContent())->toContain('connect.facebook.net/en_US/fbevents.js')->toContain('123456789012345')->toContain('FRABRILIKE_META')
            ->not->toContain(self::TOKEN)->not->toContain('data-track-event');

        $this->actingAs(User::factory()->admin()->create(['must_change_password' => false]), 'admin')->withSession([App\Services\Auth\StaffSessions::LOGIN_AT_KEY => now()->getTimestamp()])
            ->get('/admin/settings/meta-tracking')->assertOk()->assertDontSee('fbevents.js', false)->assertDontSee('FRABRILIKE_META', false);
    });

    it('loads no Pixel script when nothing is configured but still works', function () {
        $this->get('/')->assertOk()->assertDontSee('fbevents.js', false);
    });
});
