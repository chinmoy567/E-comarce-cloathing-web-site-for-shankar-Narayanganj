<?php

use App\Enums\MetaEvent;
use App\Services\Meta\MetaUserData;
use App\Support\MetaEventContract;

/*
| Spec 18: the shared event contract (08-analytics-meta 6.2, 6.4, 6.9) and identifier hashing (6.5, 6.6).
| Ported from the legacy metaEvents.contract and metaUserData unit tests.
*/

describe('event contract', function () {
    it('has exactly the seven events of 6.2 and no coupon or other event (test 15, acceptance 20)', function () {
        expect(array_map(fn ($e) => $e->value, MetaEvent::cases()))->toBe(
            ['PageView', 'ViewContent', 'Search', 'AddToCart', 'InitiateCheckout', 'AddPaymentInfo', 'Purchase'],
        );
    });

    it('lets the browser report every event but Purchase', function () {
        expect(MetaEvent::browserInitiated())->toBe(['PageView', 'ViewContent', 'Search', 'AddToCart', 'InitiateCheckout', 'AddPaymentInfo'])
            ->not->toContain('Purchase');
    });

    it('always uses BDT and hands the browser the same names and currency (test 16)', function () {
        $browser = MetaEventContract::forBrowser();

        expect(MetaEventContract::CURRENCY)->toBe('BDT')
            ->and($browser['currency'])->toBe('BDT')
            ->and(array_values($browser['events']))->toBe(array_map(fn ($e) => $e->value, MetaEvent::cases()))
            ->and($browser['events']['PURCHASE'])->toBe('Purchase');
    });

    it('generates UUID v4 event ids and a deterministic Purchase id from the Order Number (test 5)', function () {
        expect(MetaEventContract::newEventId())->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
            ->and(MetaEventContract::newEventId())->not->toBe(MetaEventContract::newEventId())
            ->and(MetaEventContract::purchaseEventId('AB1234'))->toBe('purchase:AB1234')
            ->and(MetaEventContract::purchaseEventId('AB1234'))->toBe(MetaEventContract::purchaseEventId('AB1234'));
    });
});

describe('MetaUserData hashing (test 9, acceptance 14)', function () {
    it('hashes every identifier with SHA-256 and sends no plain text', function () {
        $user = MetaUserData::from(email: 'Rahim@Example.COM ', phone: '01712345678', firstName: 'Rahim', lastName: 'Uddin')->toArray();

        expect($user['em'])->toBe(hash('sha256', 'rahim@example.com'))
            ->and($user['fn'])->toBe(hash('sha256', 'rahim'))
            ->and($user['ln'])->toBe(hash('sha256', 'uddin'));
        foreach (['em', 'ph', 'fn', 'ln'] as $key) {
            expect($user[$key])->toMatch('/^[0-9a-f]{64}$/');
        }
        expect(json_encode($user))->not->toContain('rahim@example.com')->not->toContain('01712345678');
    });

    it('turns a Bangladesh local number into the international form before hashing', function () {
        expect(MetaUserData::from(phone: '01712345678')->ph)->toBe(hash('sha256', '8801712345678'))
            ->and(MetaUserData::from(phone: '+880 1712-345678')->ph)->toBe(hash('sha256', '8801712345678'))
            ->and(MetaUserData::from(phone: '8801712345678')->ph)->toBe(hash('sha256', '8801712345678'));
    });

    it('omits fields that are empty and forwards the browser and Meta cookie values as they are', function () {
        $user = MetaUserData::from(email: '  ', phone: 'abc', ip: '203.0.113.9', userAgent: 'Mozilla/5.0', fbp: 'fb.1.1700000000.123', fbc: 'fb.1.1700000000.AbC-d')->toArray();

        expect($user)->toBe(['client_ip_address' => '203.0.113.9', 'client_user_agent' => 'Mozilla/5.0', 'fbp' => 'fb.1.1700000000.123', 'fbc' => 'fb.1.1700000000.AbC-d']);
    });

    it('has no property able to carry a password, OTP, token, Transaction ID or payment proof (test 10, acceptance 15)', function () {
        $properties = array_map(fn ($p) => $p->getName(), (new ReflectionClass(MetaUserData::class))->getProperties());

        expect($properties)->toBe(['em', 'ph', 'fn', 'ln', 'clientIpAddress', 'clientUserAgent', 'fbp', 'fbc']);
    });

    it('round-trips through the queue as the same array', function () {
        $user = MetaUserData::from(email: 'a@b.test', phone: '01712345678', ip: '203.0.113.9');

        expect(MetaUserData::fromArray($user->toArray())->toArray())->toBe($user->toArray());
    });
});
