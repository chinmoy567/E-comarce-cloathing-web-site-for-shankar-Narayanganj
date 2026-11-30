<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\StorageObject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\CartHelpers;
use Tests\Support\ImageHelpers;
use Tests\Support\StorefrontHelpers;

/*
| Spec 11: bKash payment submission (03-payment-order 3.1, tests 17 and 22, acceptance 23 and 24). The Transaction ID is
| unique across all orders at the database; the screenshot lands on the private disk; the order number alone is
| never a credential (02-customer 2.9.7).
*/

uses(RefreshDatabase::class, StorefrontHelpers::class, CartHelpers::class, ImageHelpers::class);

const PAY_PHONE = '01712345678';

beforeEach(function () {
    $this->resetStorefrontState();
    (new Database\Seeders\GeographySeeder)->run();
    config(['frabrilike.checkout.bkash_merchant_number' => '01700000000', 'frabrilike.checkout.cod_enabled' => true]);
    $this->fakeDisks();
});

/** A placed order for a fresh guest. Returns its order number. */
function placedOrder(object $t, string $method = 'BKASH', string $phone = PAY_PHONE): string
{
    return (function () use ($method, $phone) {
        $this->defaultCookies = [];
        $variant = $this->makeProduct(['base_price' => '900.00'], 10)->variants->first();
        $cookie = $this->newGuest();
        $this->addTo($cookie, $variant->id, 1)->assertOk();

        return $this->asGuest($cookie)->postJson('/api/orders', [
            'idempotency_key' => (string) Str::uuid(),
            'payment_method' => $method,
            'guest' => [
                'full_name' => 'Rahim Uddin', 'phone_number' => $phone, 'division' => 'Dhaka', 'district' => 'Dhaka',
                'area_unit_type' => 'THANA', 'area_unit_name' => 'Gulshan', 'ward_unit_type' => 'WARD',
                'ward_unit_name' => 'Ward 19', 'detailed_address' => 'House 7, Road 3',
            ],
        ])->assertCreated()->json('data.orderNumber');
    })->call($t);
}

function submitPayment(object $t, string $number, array $data)
{
    return (fn () => $this->withHeaders(['Accept' => 'application/json'])->post('/api/orders/'.$number.'/payment-submission', $data))->call($t);
}

it('stores a Transaction ID, normalised, and changes no status (acceptance 25 in part)', function () {
    $number = placedOrder($this);

    submitPayment($this, $number, ['phone_number' => PAY_PHONE, 'transaction_id' => '  9ab3k7xq2m '])->assertOk()->assertJsonPath('data.received', true);

    $order = Order::query()->firstOrFail();
    expect($order->bkash_transaction_id)->toBe('9AB3K7XQ2M')
        ->and($order->order_status)->toBe(OrderStatus::PENDING_CONFIRMATION)
        ->and($order->payment_status)->toBe(PaymentStatus::PENDING_VERIFICATION)
        ->and(AuditLog::query()->where('entity_id', $order->id)->where('action', 'payment_submitted')->count())->toBe(1);
});

it('refuses a Transaction ID already used on another order, whatever its case or spacing (test 17, acceptance 23)', function () {
    $first = placedOrder($this);
    $second = placedOrder($this, phone: '01812345678');
    submitPayment($this, $first, ['phone_number' => PAY_PHONE, 'transaction_id' => 'ABC123XYZ9'])->assertOk();

    foreach (['ABC123XYZ9', 'abc123xyz9', ' abc123xyz9 '] as $variant) {
        submitPayment($this, $second, ['phone_number' => '01812345678', 'transaction_id' => $variant])
            ->assertStatus(409)->assertJsonPath('error.code', 'TRANSACTION_ID_ALREADY_USED');
    }
    expect(Order::query()->whereNotNull('bkash_transaction_id')->count())->toBe(1);
});

it('is backed by a database unique key on the Transaction ID', function () {
    placedOrder($this);
    placedOrder($this, phone: '01812345678');
    [$a, $b] = Order::query()->pluck('id')->all();
    DB::table('orders')->where('id', $a)->update(['bkash_transaction_id' => 'DUPLICATE01']);

    expect(fn () => DB::table('orders')->where('id', $b)->update(['bkash_transaction_id' => 'DUPLICATE01']))->toThrow(\Illuminate\Database\QueryException::class);
});

it('stores a screenshot on the private disk, re-encoded, with no public path in the answer (acceptance 24)', function () {
    $number = placedOrder($this);

    $response = submitPayment($this, $number, ['phone_number' => PAY_PHONE, 'screenshot' => $this->upload('proof.jpg', $this->jpegWithExif())])->assertOk();

    $order = Order::query()->firstOrFail();
    $object = StorageObject::query()->findOrFail($order->payment_proof_object_id);
    expect($object->bucket)->toBe('private')
        ->and($object->visibility->value)->toBe('PRIVATE')
        ->and($object->mime_type)->toBe('image/webp')
        ->and($object->owner_entity_type)->toBe('payment')
        ->and($object->owner_entity_id)->toBe($order->id)
        ->and(Storage::disk('private')->exists($object->object_path))->toBeTrue()
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(strtolower($response->getContent()))->not->toContain($object->object_path)->not->toContain($object->id);
    // A direct request for the file is refused: only a signed link opens it.
    $this->get('/files/private/'.$object->id)->assertForbidden();
});

it('replaces an earlier screenshot and retires the old file', function () {
    $number = placedOrder($this);
    submitPayment($this, $number, ['phone_number' => PAY_PHONE, 'screenshot' => $this->upload('one.jpg', $this->jpegBytes())])->assertOk();
    $firstId = Order::query()->value('payment_proof_object_id');

    submitPayment($this, $number, ['phone_number' => PAY_PHONE, 'screenshot' => $this->upload('two.jpg', $this->jpegBytes(300, 300))])->assertOk();

    expect(Order::query()->value('payment_proof_object_id'))->not->toBe($firstId)
        ->and(StorageObject::query()->find($firstId)->deleted_at)->not->toBeNull();
});

it('does not keep a file when the Transaction ID turns out to be a duplicate', function () {
    $first = placedOrder($this);
    $second = placedOrder($this, phone: '01812345678');
    submitPayment($this, $first, ['phone_number' => PAY_PHONE, 'transaction_id' => 'SAMEID1234'])->assertOk();
    $before = Storage::disk('private')->allFiles();

    submitPayment($this, $second, ['phone_number' => '01812345678', 'transaction_id' => 'SAMEID1234', 'screenshot' => $this->upload('p.jpg', $this->jpegBytes())])->assertStatus(409);

    expect(Storage::disk('private')->allFiles())->toBe($before)
        ->and(Order::query()->where('phone_number', '01812345678')->value('payment_proof_object_id'))->toBeNull();
});

it('refuses a file that is not an image, whatever it is named', function () {
    $number = placedOrder($this);

    submitPayment($this, $number, ['phone_number' => PAY_PHONE, 'screenshot' => $this->upload('proof.jpg', '<html><script>alert(1)</script></html>', 'image/jpeg')])->assertStatus(400);

    expect(Order::query()->value('payment_proof_object_id'))->toBeNull()->and(Storage::disk('private')->allFiles())->toBe([]);
});

it('needs a Transaction ID or a screenshot', function () {
    $number = placedOrder($this);

    submitPayment($this, $number, ['phone_number' => PAY_PHONE])->assertStatus(400);
    submitPayment($this, $number, ['phone_number' => PAY_PHONE, 'transaction_id' => 'not valid!'])->assertStatus(400);
});

it('answers a wrong phone and an unknown order identically (test 22, §2.9.7)', function () {
    $number = placedOrder($this);

    $wrongPhone = submitPayment($this, $number, ['phone_number' => '01999999999', 'transaction_id' => 'ABC123XYZ9']);
    $unknown = submitPayment($this, 'FBK-20260101-ZZZZZZ', ['phone_number' => PAY_PHONE, 'transaction_id' => 'ABC123XYZ9']);

    expect($wrongPhone->status())->toBe(404)->and($unknown->status())->toBe(404)
        ->and($wrongPhone->json('error.code'))->toBe($unknown->json('error.code'))
        ->and($wrongPhone->json('error.message'))->toBe($unknown->json('error.message'))
        ->and(Order::query()->value('bkash_transaction_id'))->toBeNull();
});

it('refuses payment details on a COD order', function () {
    $number = placedOrder($this, 'COD');

    submitPayment($this, $number, ['phone_number' => PAY_PHONE, 'transaction_id' => 'ABC123XYZ9'])->assertStatus(409)->assertJsonPath('error.code', 'NOT_A_BKASH_ORDER');
});

it('refuses payment details once the payment is no longer awaiting verification', function () {
    $number = placedOrder($this);
    // The state machine (spec 12) owns this write; the test steps around the guard the way it does.
    DB::statement('SET @frabrilike_transition_ctx = 1');
    DB::table('orders')->update(['payment_status' => 'PAID_VERIFIED']);
    DB::statement('SET @frabrilike_transition_ctx = 0');

    submitPayment($this, $number, ['phone_number' => PAY_PHONE, 'transaction_id' => 'ABC123XYZ9'])->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_NOT_SUBMITTABLE');
});

it('has a payment-submission limiter keyed on the order, so a phone cannot be guessed', function () {
    $number = placedOrder($this);
    $codes = [];
    for ($i = 0; $i < 10; $i++) {
        $codes[] = submitPayment($this, $number, ['phone_number' => '0199999'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'transaction_id' => 'ABC123XYZ9'])->status();
    }

    expect($codes)->toContain(429)->and(array_unique(array_slice($codes, 0, 3)))->toBe([404]);
});

it('puts a rejected payment back under review on resubmission, repeatedly, with the order status constant (acceptance 25, test 18)', function () {
    $number = placedOrder($this);
    $machine = app(App\Services\Orders\OrderStateMachine::class);
    $admin = App\Models\User::factory()->admin()->create();
    $order = Order::query()->firstOrFail();
    $transactionIds = ['AAA111AAA1', 'BBB222BBB2', 'CCC333CCC3'];

    foreach ($transactionIds as $i => $transactionId) {
        submitPayment($this, $number, ['phone_number' => PAY_PHONE, 'transaction_id' => $transactionId])->assertOk();
        expect($order->fresh()->payment_status)->toBe(PaymentStatus::PENDING_VERIFICATION);

        if ($i < 2) {
            $machine->transitionPaymentStatus($order->id, PaymentStatus::REJECTED, App\Services\Orders\TransitionContext::user($admin, 'Transaction not found'));
            expect($order->fresh()->payment_status)->toBe(PaymentStatus::REJECTED);
        }
    }

    $fresh = $order->fresh();
    expect($fresh->order_status)->toBe(OrderStatus::PENDING_CONFIRMATION)
        ->and($fresh->bkash_transaction_id)->toBe('CCC333CCC3')
        ->and(DB::table('order_status_history')->where('order_id', $order->id)->where('status_field', 'order_status')->count())->toBe(1) // only "Order placed"
        // Every earlier submission stays recoverable from the audit trail.
        ->and(AuditLog::query()->where('entity_id', $order->id)->where('action', 'payment_submitted')->get()
            ->map(fn ($log) => $log->previous_value['transactionId'] ?? null)->filter()->values()->all())->toBe(['AAA111AAA1', 'BBB222BBB2']);
});
