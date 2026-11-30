<?php

namespace App\Services\Orders;

use App\Enums\ActorType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\Conflict;
use App\Exceptions\NotFound;
use App\Models\Order;
use App\Models\StorageObject;
use App\Services\Audit\AuditLogger;
use App\Services\Storage\StorageService;
use App\Support\Phone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * bKash payment information after the order exists (03-payment-order 3.1: place the order, send the money, then
 * submit the Transaction ID and/or screenshot). The caller has no session, so ownership is the order number AND
 * the order's phone number matched in one query: a wrong pair and an unknown order look identical (02-customer
 * 2.9.7), so the order number alone is never a credential.
 *
 * The Transaction ID is unique across all orders (a database unique key on the trimmed, upper-cased value). The
 * screenshot goes to the private disk, re-encoded, and is written before the row with a compensating delete.
 * No status is written here directly: an order awaiting verification stays awaiting verification, and a rejected
 * payment's resubmission moves the payment status back through the state machine (spec 12).
 */
final class PaymentSubmissionService
{
    public function __construct(
        private readonly StorageService $storage,
        private readonly AuditLogger $audit,
        private readonly OrderStateMachine $machine,
    ) {}

    /**
     * @throws NotFound NOT_FOUND for an unknown order or a wrong phone
     * @throws Conflict NOT_A_BKASH_ORDER | PAYMENT_NOT_SUBMITTABLE | TRANSACTION_ID_ALREADY_USED
     */
    public function submit(string $orderNumber, string $phone, ?string $transactionId, ?UploadedFile $screenshot): Order
    {
        $order = Order::query()
            ->where('order_number', strtoupper(trim($orderNumber)))
            ->where('phone_number', Phone::isValid($phone) ? Phone::normalize($phone) : '')
            ->first() ?? throw new NotFound('Order not found.');

        $this->assertSubmittable($order);

        $stored = $screenshot === null ? null : $this->storage->writeImage($screenshot, 'private', 'payment', $order->id);
        $previousProof = null;

        try {
            $order = DB::transaction(function () use ($order, $transactionId, $stored, &$previousProof) {
                $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                $this->assertSubmittable($locked);

                $before = ['hasTransactionId' => $locked->bkash_transaction_id !== null, 'hasProof' => $locked->payment_proof_object_id !== null];
                // The earlier submission stays recoverable from the audit trail (5.21.2) once it is overwritten.
                $previousTransactionId = $locked->bkash_transaction_id;
                $wasRejected = $locked->payment_status === PaymentStatus::REJECTED;

                if ($transactionId !== null) {
                    $locked->bkash_transaction_id = strtoupper(trim($transactionId));
                }
                if ($stored !== null) {
                    $previousProof = $locked->payment_proof_object_id;
                    $locked->payment_proof_object_id = $this->storage->register($stored, null)->id;
                }
                $locked->save();

                $this->audit->append([
                    'entity_type' => 'order',
                    'entity_id' => $locked->id,
                    'action' => 'payment_submitted',
                    'previous_value' => $before + ($previousTransactionId !== null ? ['transactionId' => $previousTransactionId] : []),
                    'new_value' => ['hasTransactionId' => $locked->bkash_transaction_id !== null, 'hasProof' => $locked->payment_proof_object_id !== null],
                    'actor_type' => ActorType::SYSTEM,
                ]);

                // 5.21.2: a resubmission after a rejection puts the payment back under review; the order status
                // does not change. The state machine is the only writer of that status.
                if ($wasRejected) {
                    $this->machine->transitionPaymentStatus($locked->id, PaymentStatus::PENDING_VERIFICATION, TransitionContext::customer('Customer resubmitted payment details'));
                }

                return $locked->refresh();
            });
        } catch (Throwable $e) {
            if ($stored !== null) {
                $this->storage->discard($stored); // no orphaned private file
            }
            if ($e instanceof UniqueConstraintViolationException && str_contains($e->getMessage(), 'orders_bkash_transaction_id_key')) {
                throw Conflict::withCode('TRANSACTION_ID_ALREADY_USED', 'This Transaction ID has already been used on an order.', [['field' => 'transaction_id', 'message' => 'Already used.']]);
            }
            throw $e;
        }

        // The replaced screenshot is retired only after the new one is safely recorded.
        if ($previousProof !== null && ($old = StorageObject::query()->find($previousProof)) !== null && $old->deleted_at === null) {
            try {
                $this->storage->delete($old);
            } catch (Throwable) {
                // A leftover private file is harmless; the registry row stays accurate.
            }
        }

        return $order;
    }

    private function assertSubmittable(Order $order): void
    {
        if ($order->payment_method !== PaymentMethod::BKASH) {
            throw Conflict::withCode('NOT_A_BKASH_ORDER', 'Payment details can only be added to a bKash order.');
        }
        $open = [PaymentStatus::PENDING_VERIFICATION, PaymentStatus::REJECTED];
        if (! in_array($order->payment_status, $open, true) || $order->order_status === OrderStatus::CANCELLED) {
            throw Conflict::withCode('PAYMENT_NOT_SUBMITTABLE', 'Payment details can no longer be changed for this order.');
        }
    }
}
