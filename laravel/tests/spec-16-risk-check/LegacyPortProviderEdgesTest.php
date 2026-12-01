<?php

use App\Enums\RiskLevel;
use App\Services\Fraud\Providers\BdCourierProvider;
use App\Services\Fraud\Providers\RiskCheckResult;
use App\Services\Fraud\Providers\RiskProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
| Spec 16, step 24 port of legacy provider-mapping.unit and provider-request.unit cases that had no Pest twin: the
| remaining unrecognised-band and bad-count rows, the result shape, the base-URL form, the HTTP status rows with their exact
| message and detail, and "no failure ever carries the key" across every failure kind (09 7.4, 7.5, 7.8, 7.9).
| Http::fake only; the provider is never contacted.
*/

const RISK_EDGE_BASE = 'https://courier.example.test/api';
const RISK_EDGE_KEY = 'TEST-ONLY-BDCOURIER-KEY-81d3c7';
const RISK_EDGE_FULL = ['total_parcel' => 25, 'success_parcel' => 22, 'cancelled_parcel' => 3, 'success_ratio' => 88];

/** A fresh fake each time: Laravel keeps earlier stubs and the first match wins. */
function riskEdgeFake(mixed $reply): void
{
    app()->forgetInstance(Factory::class);
    Http::clearResolvedInstance(Factory::class);
    Http::fake(['*' => $reply]);
}

function riskEdgeBody(array $summary, ?array $verdict = null): array
{
    return ['status' => 'success', 'data' => ['summary' => $summary]] + ($verdict === null ? [] : ['risk_verdict' => $verdict]);
}

describe('mapping (test 5 to 7; 7.5, 7.8)', function () {
    it('maps :dataset to UNKNOWN, logs it once, and never guesses (test 7)', function (array $body) {
        Log::spy();

        expect(BdCourierProvider::map($body)->riskLevel)->toBe(RiskLevel::UNKNOWN);
        Log::shouldHaveReceived('warning')->once();
    })->with([
        'a missing risk_verdict' => [riskEdgeBody(RISK_EDGE_FULL)],
        'the string "null"' => [riskEdgeBody(RISK_EDGE_FULL, ['level' => 'null'])],
        'a null level' => [riskEdgeBody(RISK_EDGE_FULL, ['level' => null])],
        'an empty verdict' => [riskEdgeBody(RISK_EDGE_FULL, [])],
        'a verdict with no level' => [riskEdgeBody(RISK_EDGE_FULL, ['reason' => 'x'])],
    ]);

    it('turns a count that is :dataset into null rather than a coerced or invented number', function (mixed $bad) {
        $result = BdCourierProvider::map(riskEdgeBody(['total_parcel' => 10, 'success_parcel' => $bad, 'cancelled_parcel' => $bad], ['level' => 'low']));

        expect($result->totalOrders)->toBe(10)->and($result->successfulOrders)->toBeNull()->and($result->returnedOrders)->toBeNull();
    })->with([
        'a numeric string' => ['5'],
        'a negative number' => [-1],
        'a fraction' => [2.5],
        'null' => [null],
        'a boolean' => [true],
        'a list' => [[3]],
    ]);

    it('returns exactly the six result fields: success_ratio is derived for display, never mapped', function () {
        $keys = array_map(fn ($p) => $p->getName(), (new ReflectionClass(RiskCheckResult::class))->getProperties());

        expect($keys)->toBe(['riskLevel', 'riskScore', 'totalOrders', 'successfulOrders', 'returnedOrders', 'raw']);
    });

    it('does not log a history-less answer as an unrecognised band', function () {
        Log::spy();

        BdCourierProvider::map(riskEdgeBody(['total_parcel' => 0], ['level' => 'high']));

        Log::shouldNotHaveReceived('warning');
    });
});

describe('the outbound call (test 4, 9; 7.4, 7.8)', function () {
    beforeEach(function () {
        config([
            'services.bd_courier' => ['base_url' => RISK_EDGE_BASE, 'api_key' => RISK_EDGE_KEY],
            'services.outbound_resolve' => ['courier.example.test' => ['203.0.113.50']],
        ]);
    });

    it('tolerates a trailing slash on the base URL', function () {
        config(['services.bd_courier.base_url' => RISK_EDGE_BASE.'/']);
        riskEdgeFake(Http::response(riskEdgeBody(RISK_EDGE_FULL, ['level' => 'low'])));

        (new BdCourierProvider)->check('01712345678');

        Http::assertSent(fn ($r) => $r->url() === RISK_EDGE_BASE.'/courier-check');
    });

    it('carries the key in the Authorization header only, never in the URL or body', function () {
        riskEdgeFake(Http::response(riskEdgeBody(RISK_EDGE_FULL, ['level' => 'low'])));

        (new BdCourierProvider)->check('01712345678');

        Http::assertSent(fn ($r) => ! str_contains($r->url(), RISK_EDGE_KEY) && ! str_contains($r->body(), RISK_EDGE_KEY) && $r->hasHeader('Authorization', 'Bearer '.RISK_EDGE_KEY));
    });

    it('reports HTTP :dataset as an error status carrying only the status number', function (int $status) {
        riskEdgeFake(Http::response(['error' => 'upstream said '.RISK_EDGE_KEY], $status));

        try {
            (new BdCourierProvider)->check('01712345678');
            $this->fail('Expected a failure.');
        } catch (RiskProviderException $e) {
            expect($e->getMessage())->toBe('Risk provider returned an error status.')->and($e->detail)->toBe(['httpStatus' => $status]);
        }
    })->with([500, 502, 503, 401, 429]);

    it('names an unreachable provider and a non-JSON body distinctly, with fixed messages', function () {
        riskEdgeFake(fn () => throw new ConnectionException('socket hang up Bearer '.RISK_EDGE_KEY));
        try {
            (new BdCourierProvider)->check('01712345678');
            $this->fail('Expected a failure.');
        } catch (RiskProviderException $e) {
            expect($e->getMessage())->toBe('Risk provider could not be reached.')->and($e->detail)->toBe(['reason' => 'unreachable']);
        }

        riskEdgeFake(Http::response('<html>gateway</html>', 200));
        try {
            (new BdCourierProvider)->check('01712345678');
            $this->fail('Expected a failure.');
        } catch (RiskProviderException $e) {
            expect($e->getMessage())->toBe('Risk provider returned a non-JSON response.');
        }
    });

    it('treats a well-formed answer of the wrong shape as a failure', function () {
        riskEdgeFake(Http::response(['status' => 'error', 'message' => 'quota exceeded']));

        expect(fn () => (new BdCourierProvider)->check('01712345678'))->toThrow(RiskProviderException::class, 'Unrecognised risk provider response shape.');
    });

    it('never lets the key into a failure message or detail, whatever the failure: :dataset', function (Closure $reply) {
        riskEdgeFake($reply);

        try {
            (new BdCourierProvider)->check('01712345678');
            $this->fail('Expected a failure.');
        } catch (RiskProviderException $e) {
            expect($e->getMessage().json_encode($e->detail))->not->toContain(RISK_EDGE_KEY);
        }
    })->with([
        'a thrown error naming the key' => [fn () => throw new ConnectionException('boom '.RISK_EDGE_KEY)],
        'a 500 echoing the key' => [fn () => Http::response(['detail' => RISK_EDGE_KEY], 500)],
        'a 200 whose body is the key' => [fn () => Http::response(RISK_EDGE_KEY, 200)],
        'a wrong-shape body echoing the key' => [fn () => Http::response(['status' => 'error', 'echo' => RISK_EDGE_KEY])],
    ]);
});
