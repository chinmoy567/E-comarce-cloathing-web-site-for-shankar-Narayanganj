<?php

use App\Enums\RiskLevel;
use App\Services\Fraud\Providers\BdCourierProvider;
use App\Services\Fraud\Providers\RiskProviderException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
| The BD Courier adapter (port of the legacy provider-mapping.unit and provider-request.unit suites; spec 16 tests 5 to 7, 9).
| No outside call is made: the HTTP client is faked. Bodies carry only the fields of the documented contract.
*/

const BD_BASE = 'https://courier.example.test/api';
const BD_KEY = 'TEST-ONLY-BDCOURIER-KEY-81d3c7';
const FULL = ['total_parcel' => 25, 'success_parcel' => 22, 'cancelled_parcel' => 3, 'success_ratio' => 88];

function bdBody(array $summary, mixed $level = null, array $extra = []): array
{
    return ['status' => 'success', 'data' => ['summary' => $summary]] + ($level === null ? [] : ['risk_verdict' => ['level' => $level]]) + $extra;
}

describe('mapping a response', function () {
    it('maps each documented provider band', function (string $band, RiskLevel $level) {
        expect(BdCourierProvider::map(bdBody(FULL, $band))->riskLevel)->toBe($level);
    })->with([
        ['safe', RiskLevel::LOW], ['low', RiskLevel::LOW], ['medium', RiskLevel::MEDIUM], ['high', RiskLevel::HIGH],
        ['danger', RiskLevel::HIGH], ['low_risk', RiskLevel::LOW], ['medium_risk', RiskLevel::MEDIUM], ['high_risk', RiskLevel::HIGH], ['HIGH_RISK', RiskLevel::HIGH],
    ]);

    it('maps an unrecognised or missing band to UNKNOWN, never guessed, and logs it (test 7)', function (mixed $band) {
        Log::spy();
        $result = BdCourierProvider::map(bdBody(FULL, $band));

        expect($result->riskLevel)->toBe(RiskLevel::UNKNOWN);
        Log::shouldHaveReceived('warning')->once();
    })->with(['extreme', 'critical', '', 42, [['high']]]);

    it('does not log a recognised band', function () {
        Log::spy();
        BdCourierProvider::map(bdBody(FULL, 'medium'));
        Log::shouldNotHaveReceived('warning');
    });

    it('maps the counts and has no score, whatever stray numbers the body carries', function () {
        $result = BdCourierProvider::map(bdBody(FULL, 'high', ['risk_score' => 77, 'score' => 12]));

        expect($result->totalOrders)->toBe(25)->and($result->successfulOrders)->toBe(22)->and($result->returnedOrders)->toBe(3)
            ->and($result->riskScore)->toBeNull();
    });

    it('keeps an absent or unclean field null, never 0 (test 6, §7.5)', function (array $summary, array $expected) {
        $result = BdCourierProvider::map(bdBody($summary, 'medium'));

        expect([$result->totalOrders, $result->successfulOrders, $result->returnedOrders])->toBe($expected)->and($result->riskLevel)->toBe(RiskLevel::MEDIUM);
    })->with([
        'success absent' => [['total_parcel' => 10, 'cancelled_parcel' => 2], [10, null, 2]],
        'cancelled absent' => [['total_parcel' => 10, 'success_parcel' => 8], [10, 8, null]],
        'total absent' => [['success_parcel' => 8, 'cancelled_parcel' => 2], [null, 8, 2]],
        'all absent' => [[], [null, null, null]],
        'numeric string' => [['total_parcel' => 10, 'success_parcel' => '5', 'cancelled_parcel' => '5'], [10, null, null]],
        'negative' => [['total_parcel' => 10, 'success_parcel' => -1, 'cancelled_parcel' => 2.5], [10, null, null]],
    ]);

    it('treats zero parcels as UNKNOWN with null counts, even when the provider band says high (test 5, §7.8)', function (string $band) {
        $result = BdCourierProvider::map(bdBody(['total_parcel' => 0, 'success_parcel' => 0, 'cancelled_parcel' => 0], $band));

        expect($result->riskLevel)->toBe(RiskLevel::UNKNOWN)
            ->and([$result->totalOrders, $result->successfulOrders, $result->returnedOrders, $result->riskScore])->toBe([null, null, null, null]);
    })->with(['high', 'danger', 'medium']);

    it('keeps the parsed body as raw, for audit', function () {
        $body = bdBody(FULL, 'safe', ['providerOnly' => 'x']);

        expect(BdCourierProvider::map($body)->raw)->toBe($body);
    });

    it('treats a malformed answer as a failure, not a result', function (mixed $body) {
        BdCourierProvider::map($body);
    })->with([
        'status not success' => [['status' => 'error', 'data' => ['summary' => FULL]]],
        'status missing' => [['data' => ['summary' => FULL]]],
        'data missing' => [['status' => 'success']],
        'data not an object' => [['status' => 'success', 'data' => 'x']],
        'summary missing' => [['status' => 'success', 'data' => []]],
        'summary a list' => [['status' => 'success', 'data' => ['summary' => [1, 2]]]],
    ])->throws(RiskProviderException::class);
});

describe('the outbound request', function () {
    beforeEach(function () {
        config([
            'services.bd_courier' => ['base_url' => BD_BASE, 'api_key' => BD_KEY],
            'services.outbound_resolve' => ['courier.example.test' => ['203.0.113.50']],
        ]);
    });

    it('sends one POST with the bearer key and the phone as the only body field (test 9, §7.9)', function () {
        Http::fake(['*' => Http::response(bdBody(FULL, 'low'))]);

        $result = (new BdCourierProvider)->check('01712345678');

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            return $request->method() === 'POST'
                && $request->url() === BD_BASE.'/courier-check'
                && $request->hasHeader('Authorization', 'Bearer '.BD_KEY)
                && $request->data() === ['phone' => '01712345678'];
        });
        expect($result->riskLevel)->toBe(RiskLevel::LOW);
    });

    it('is not configured without a key, and refuses to call', function () {
        config(['services.bd_courier.api_key' => '']);
        Http::fake();

        expect((new BdCourierProvider)->isConfigured())->toBeFalse();
        expect(fn () => (new BdCourierProvider)->check('01712345678'))->toThrow(RiskProviderException::class);
        Http::assertNothingSent();
    });

    it('turns a provider error status, a timeout and non-JSON into a sanitised failure with no key in it', function (callable $fake) {
        Http::fake(['*' => $fake]);

        try {
            (new BdCourierProvider)->check('01712345678');
            $this->fail('Expected a failure.');
        } catch (RiskProviderException $e) {
            expect($e->getMessage().json_encode($e->detail))->not->toContain(BD_KEY)->not->toContain('courier.example.test');
        }
    })->with([
        '500' => [fn () => Http::response('boom', 500)],
        '401' => [fn () => Http::response(['message' => 'bad key'], 401)],
        'non-JSON' => [fn () => Http::response('<html>', 200)],
        'timeout' => [fn () => throw new Illuminate\Http\Client\ConnectionException('cURL error 28: timed out')],
    ]);

    it('refuses a host that resolves to a private address, and sends nothing', function () {
        config(['services.outbound_resolve' => ['courier.example.test' => ['10.0.0.5']]]);
        Http::fake();

        expect(fn () => (new BdCourierProvider)->check('01712345678'))->toThrow(RiskProviderException::class);
        Http::assertNothingSent();
    });
});
