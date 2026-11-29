<?php

use App\Exceptions\ValidationFailed;
use App\Support\Phone;

/*
| Spec 02 acceptance 9 (port of legacy spec-01-auth/phone.test.ts). Pure unit
| test (shape S4): this helper is the single reason two phone strings for one
| person compare equal, which customer reuse (§2.9.4), the risk-check cache
| (§7.6) and the per-customer coupon limit (§8.8) depend on.
*/

it('normalizes each accepted form to the canonical number (acceptance 9)', function (string $input) {
    expect(Phone::normalize($input))->toBe('01712345678');
})->with(['+8801712345678', '8801712345678', '01712345678']);

it('ignores separators people type', function (string $input) {
    expect(Phone::normalize($input))->toBe('01712345678');
})->with(['+880 1712-345678', '01712 345 678', '(017) 1234-5678', '017.1234.5678', '880 1712345678']);

it('accepts every valid operator prefix 013-019', function (int $digit) {
    expect(Phone::normalize("01{$digit}12345678"))->toBe("01{$digit}12345678");
})->with([3, 4, 5, 6, 7, 8, 9]);

it('rejects an invalid number', function (string $input) {
    expect(fn () => Phone::normalize($input))->toThrow(ValidationFailed::class);
})->with([
    'too short' => '0171234567',
    'too long' => '017123456789',
    'operator 012' => '01212345678',
    'operator 010' => '01012345678',
    'landline' => '02712345678',
    'wrong country code' => '+9171234567890',
    'empty' => '',
    'non-numeric' => 'not-a-number',
]);

it('never echoes the rejected value in the error', function () {
    try {
        Phone::normalize('01999');
        $this->fail('should have thrown');
    } catch (ValidationFailed $e) {
        expect($e->getMessage())->not->toContain('01999')
            ->and(json_encode($e->details()))->not->toContain('01999')
            ->and($e->details()[0]['field'])->toBe('phone_number');
    }
});

it('isValid agrees with normalize without throwing', function () {
    expect(Phone::isValid('+8801712345678'))->toBeTrue()
        ->and(Phone::isValid('0171234567'))->toBeFalse();
});
