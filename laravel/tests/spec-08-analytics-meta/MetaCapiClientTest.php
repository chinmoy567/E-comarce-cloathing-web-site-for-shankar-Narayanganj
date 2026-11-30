<?php

use App\Enums\MetaEventStatus;
use App\Models\MetaEventLog;
use App\Services\Meta\MetaCapiClient;
use App\Services\Meta\MetaUserData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\MetaHelpers;

/*
| Spec 18: the Conversions API client (08-analytics-meta 6.1, 6.7, 6.8). No outside call is made; Http::fake stands in
| for Meta. Ported from the legacy metaCapi.send and metaCapi.fanout unit tests.
*/

uses(RefreshDatabase::class, MetaHelpers::class);

beforeEach(fn () => $this->metaSetup());

function pageView(string $id = 'evt-1'): array
{
    return ['event_name' => 'PageView', 'event_id' => $id, 'event_time' => 1_700_000_000, 'event_source_url' => 'https://frabrilike.com/'];
}

function visitor(): MetaUserData
{
    return MetaUserData::from(email: 'a@b.test', ip: '203.0.113.9', userAgent: 'UA');
}

describe('one destination', function () {
    it('posts the documented body to the Graph API and records SENT with the pixel (acceptance 1)', function () {
        $this->fakeMeta();
        $this->savePixel('111111111111111', ['test_event_code' => null]);

        app(MetaCapiClient::class)->sendEvent(pageView(), visitor());

        $requests = $this->metaRequests();
        expect($requests)->toHaveCount(1)
            ->and($requests[0]->url())->toBe('https://graph.facebook.com/v26.0/111111111111111/events');
        $event = $this->sentEvent();
        expect($event['event_name'])->toBe('PageView')->and($event['event_id'])->toBe('evt-1')
            ->and($event['action_source'])->toBe('website')->and($event['event_source_url'])->toBe('https://frabrilike.com/')
            ->and($requests[0]->data())->not->toHaveKey('test_event_code');

        $log = MetaEventLog::query()->sole();
        expect($log->status)->toBe(MetaEventStatus::SENT)->and($log->pixel_id)->toBe('111111111111111')
            ->and($log->channel)->toBe('CAPI')->and($log->http_status)->toBe(200)->and($log->event_id)->toBe('evt-1');
    });

    it('sends the token in the body, never in the URL, and the test event code beside data (6.7)', function () {
        $this->fakeMeta();
        $this->savePixel('111111111111111', ['test_event_code' => 'TEST123']);

        app(MetaCapiClient::class)->sendEvent(pageView(), visitor());

        $request = $this->metaRequests()[0];
        expect($request->url())->not->toContain('EAAB')->not->toContain('access_token')
            ->and($request->data()['access_token'])->toBe(self::TOKEN)
            ->and($request->data()['test_event_code'])->toBe('TEST123');
    });

    it('sends only hashed identifiers in user_data (acceptance 14)', function () {
        $this->fakeMeta();
        $this->savePixel();

        app(MetaCapiClient::class)->sendEvent(pageView(), visitor());

        $userData = $this->sentEvent()['user_data'];
        expect($userData['em'])->toMatch('/^[0-9a-f]{64}$/')->and($userData['client_ip_address'])->toBe('203.0.113.9');
        expect(json_encode($this->metaRequests()[0]->data()))->not->toContain('a@b.test');
    });

    it('drops empty custom data and carries value and currency when given (6.5)', function () {
        $this->fakeMeta();
        $this->savePixel();

        app(MetaCapiClient::class)->sendEvent(pageView() + ['value' => 1060.0, 'currency' => 'BDT', 'search_string' => null], visitor());

        expect($this->sentEvent()['custom_data'])->toBe(['value' => 1060.0, 'currency' => 'BDT']);
    });
});

describe('failure isolation (acceptance 10, 11, tests 11, 12)', function () {
    it('records FAILED on a 500, never throws, makes one attempt and never leaks the token', function () {
        $this->fakeMeta(Http::response('boom '.self::TOKEN, 500));
        $this->savePixel();

        app(MetaCapiClient::class)->sendEvent(pageView(), visitor());

        expect($this->metaRequests())->toHaveCount(1);
        $log = MetaEventLog::query()->sole();
        expect($log->status)->toBe(MetaEventStatus::FAILED)->and($log->http_status)->toBe(500)
            ->and($log->error_message)->not->toContain(self::TOKEN)->and($log->error_message)->toContain('[redacted]');
    });

    it('records FAILED on a timeout, never throws and makes one attempt', function () {
        $attempts = 0;
        $this->fakeMeta(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('cURL error 28: Operation timed out');
        });
        $this->savePixel();

        app(MetaCapiClient::class)->sendEvent(pageView(), visitor());

        expect($attempts)->toBe(1)
            ->and(MetaEventLog::query()->sole()->status)->toBe(MetaEventStatus::FAILED);
    });

    it('lets one pixel fail without stopping the next', function () {
        $this->fakeMeta(Http::sequence()->push('nope', 400)->push(['events_received' => 1], 200));
        $this->savePixel('111111111111111');
        $this->savePixel('222222222222222');

        app(MetaCapiClient::class)->sendEvent(pageView(), visitor());

        expect(MetaEventLog::query()->get()->mapWithKeys(fn ($l) => [$l->pixel_id => $l->status->value])->sortKeys()->all())
            ->toBe(['111111111111111' => 'FAILED', '222222222222222' => 'SENT']);
    });

    it('records FAILED for a saved token that cannot be decrypted, and still sends to the others', function () {
        $this->fakeMeta();
        $broken = $this->savePixel('111111111111111');
        DB::table('meta_pixels')->where('id', $broken->id)->update(['access_token_ciphertext' => 'not-encrypted']);
        $this->savePixel('222222222222222');

        app(MetaCapiClient::class)->sendEvent(pageView(), visitor());

        expect($this->metaRequests())->toHaveCount(1)
            ->and(MetaEventLog::query()->where('pixel_id', '111111111111111')->sole()->status)->toBe(MetaEventStatus::FAILED)
            ->and(MetaEventLog::query()->where('pixel_id', '222222222222222')->sole()->status)->toBe(MetaEventStatus::SENT);
    });
});

describe('destinations', function () {
    it('fans out to every enabled pixel with its own token and the same event_id (6.4)', function () {
        $this->fakeMeta();
        $this->savePixel('111111111111111');
        $this->savePixel('222222222222222', ['access_token_ciphertext' => 'EAAB-other-token-0987654321-zyxwvutsrq']);
        $this->savePixel('333333333333333', ['is_enabled' => false]);

        app(MetaCapiClient::class)->sendEvent(pageView('shared-id'), visitor());

        $requests = $this->metaRequests();
        expect($requests)->toHaveCount(2)
            ->and(collect($requests)->map(fn ($r) => $r->data()['data'][0]['event_id'])->unique()->values()->all())->toBe(['shared-id'])
            ->and(collect($requests)->map(fn ($r) => $r->data()['access_token'])->sort()->values()->all())->toBe(collect(['EAAB-other-token-0987654321-zyxwvutsrq', self::TOKEN])->sort()->values()->all());
    });

    it('uses the env pixel only while no pixel has been saved', function () {
        $this->fakeMeta();
        config(['services.meta.pixel_id' => '999999999999999', 'services.meta.access_token' => 'EAAB-env-token-0000000000-abcdefghij', 'services.meta.test_event_code' => 'TESTENV']);

        app(MetaCapiClient::class)->sendEvent(pageView(), visitor());
        expect($this->metaRequests()[0]->url())->toContain('/999999999999999/events')
            ->and($this->metaRequests()[0]->data()['test_event_code'])->toBe('TESTENV');

        $this->fakeMeta();
        $this->savePixel('111111111111111');
        app(MetaCapiClient::class)->sendEvent(pageView('evt-2'), visitor());
        expect($this->metaRequests())->toHaveCount(1)->and($this->metaRequests()[0]->url())->toContain('/111111111111111/events');
    });

    it('sends nowhere when every saved pixel is disabled', function () {
        $this->fakeMeta();
        config(['services.meta.pixel_id' => '999999999999999', 'services.meta.access_token' => 'EAAB-env-token-0000000000-abcdefghij']);
        $this->savePixel('111111111111111', ['is_enabled' => false]);

        app(MetaCapiClient::class)->sendEvent(pageView(), visitor());

        expect($this->metaRequests())->toBe([])->and(MetaEventLog::query()->sole()->status)->toBe(MetaEventStatus::SKIPPED);
    });

    it('records SKIPPED and makes no call when Meta is not configured (acceptance 17, test 13)', function () {
        $this->fakeMeta();

        app(MetaCapiClient::class)->sendEvent(pageView(), visitor());

        expect($this->metaRequests())->toBe([]);
        $log = MetaEventLog::query()->sole();
        expect($log->status)->toBe(MetaEventStatus::SKIPPED)->and($log->pixel_id)->toBeNull();
    });

    it('refuses a non-https Graph URL through SafeHttp and records FAILED', function () {
        $this->fakeMeta();
        $this->savePixel();
        config(['services.meta.base_url' => 'http://graph.facebook.com']);

        app(MetaCapiClient::class)->sendEvent(pageView(), visitor());

        expect($this->metaRequests())->toBe([])->and(MetaEventLog::query()->sole()->status)->toBe(MetaEventStatus::FAILED);
    });
});
