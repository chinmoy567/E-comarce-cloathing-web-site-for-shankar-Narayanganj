<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\AppException;
use App\Exceptions\NotFound;
use App\Exceptions\ValidationFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Orders\CodCollectionRequest;
use App\Http\Requests\Admin\Orders\OrderListRequest;
use App\Http\Requests\Admin\Orders\ReasonRequest;
use App\Http\Requests\Admin\Orders\RejectPaymentRequest;
use App\Http\Requests\Admin\Orders\UpdateOrderRequest;
use App\Models\Order;
use App\Models\User;
use App\Models\CourierRequest;
use App\Services\Courier\ShipmentViewBuilder;
use App\Services\Orders\AdminOrderService;
use App\Services\Storage\StorageService;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Back-office orders (spec 13). Each route carries its own can:<permission> middleware. No method here writes a status:
 * every action is a call into AdminOrderService, which calls OrderStateMachine (spec 12).
 *
 * A refused business rule (409 and friends) goes back to the page as a message for a browser, and stays the standard
 * JSON error for a client that asks for JSON.
 */
final class OrderController extends Controller
{
    public function __construct(
        private readonly AdminOrderService $orders,
        private readonly StorageService $storage,
        private readonly ShipmentViewBuilder $shipmentViews,
    ) {}

    public function index(OrderListRequest $request): View
    {
        $filters = $request->filterValues();

        return view('admin.orders.index', [
            'orders' => $this->orders->paginate($filters, $request->pageSize(), $request->page())->withQueryString(),
            'filters' => $filters,
            'tabs' => AdminOrderService::tabs(),
        ]);
    }

    public function show(Request $request, string $orderNumber): View|JsonResponse
    {
        $order = $this->orders->find($orderNumber);
        $detail = $this->orders->detail($order, $request->user('admin'));

        if ($request->expectsJson()) {
            return ApiResponse::ok($this->summary($detail));
        }

        $actor = $request->user('admin');

        return view('admin.orders.show', $detail + [
            'shipmentView' => $this->shipmentViews->build($order, $actor),
            // The courier list is data (04-courier 4.9); only someone who may pick a courier needs it.
            'couriers' => $actor->can('courier.select') ? $this->shipmentViews->courierOptions() : [],
            'callHistory' => $this->callHistory($order, $actor),
        ]);
    }

    /**
     * The last courier calls for this order's shipment: operation, outcome, time. Never the digest, never customer data.
     *
     * @return list<array<string, mixed>>
     */
    private function callHistory(Order $order, User $actor): array
    {
        if (! $actor->can('shipment.view') || $order->shipment === null) {
            return [];
        }

        return CourierRequest::query()->where('shipment_id', $order->shipment->id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(10)->get()
            ->map(fn (CourierRequest $r) => [
                'operation' => $r->operation->value,
                'succeeded' => $r->succeeded,
                'durationMs' => $r->duration_ms,
                'errorMessage' => $r->error_message,
                'createdAt' => $r->created_at->toIso8601String(),
            ])->all();
    }

    public function history(Request $request, string $orderNumber): JsonResponse
    {
        $order = $this->orders->find($orderNumber);

        return ApiResponse::ok(array_map(fn ($h) => [
            'field' => $h->status_field->value,
            'previous' => $h->previous_status,
            'new' => $h->new_status,
            'reason' => $h->reason,
            'by' => $h->actor?->user_identifier,
            'actorType' => $h->actor_type->value,
            'at' => $h->created_at->toIso8601String(),
        ], $this->orders->history($order)));
    }

    /** The payment panel (5.3). The submission trail also needs payment.review (spec 13 open question 5). */
    public function payment(Request $request, string $orderNumber): JsonResponse
    {
        $order = $this->orders->find($orderNumber);
        $trail = $request->user('admin')->can('payment.review') ? $this->orders->paymentEvents($order) : [];

        return ApiResponse::ok([
            'method' => $order->payment_method->value,
            'status' => $order->payment_status->value,
            'amountDue' => $order->total_amount,
            'transactionId' => $order->bkash_transaction_id,
            'hasScreenshot' => $order->payment_proof_object_id !== null,
            'lastRejectedAt' => $order->last_payment_rejected_at?->toIso8601String(),
            'events' => array_map(fn ($e) => [
                'kind' => $e['kind'],
                'at' => $e['at']->toIso8601String(),
                'transactionId' => $e['transactionId'],
                'hasScreenshot' => $e['hasProof'],
                'reason' => $e['reason'],
                'by' => $e['by'],
            ], $trail),
        ]);
    }

    /** Sends the viewer to a short-lived signed link for the payment screenshot; the disk path never reaches the page. */
    public function proof(string $orderNumber): RedirectResponse
    {
        $order = $this->orders->find($orderNumber);
        $object = $order->paymentProof;
        if ($object === null || $object->deleted_at !== null) {
            throw new NotFound('This order has no payment screenshot.');
        }

        return redirect()->away($this->storage->temporaryUrl($object))->withHeaders(['Cache-Control' => 'no-store']);
    }

    public function verifyPayment(Request $request, string $orderNumber): RedirectResponse|JsonResponse
    {
        return $this->act($request, fn () => $this->orders->verifyPayment($orderNumber, $request->user('admin')), 'Payment verified. You can now confirm the order.');
    }

    public function rejectPayment(RejectPaymentRequest $request, string $orderNumber): RedirectResponse|JsonResponse
    {
        return $this->act($request, fn () => $this->orders->rejectPayment(
            $orderNumber, $request->user('admin'), $request->validated('reason'), $request->validated('reasonCode'),
        ), 'Payment rejected. Call the customer so they can resubmit; the order stays open.');
    }

    public function confirm(Request $request, string $orderNumber): RedirectResponse|JsonResponse
    {
        return $this->act($request, fn () => $this->orders->confirm($orderNumber, $request->user('admin')), 'Order confirmed.');
    }

    public function codConfirm(Request $request, string $orderNumber): RedirectResponse|JsonResponse
    {
        return $this->act($request, fn () => $this->orders->confirmCod($orderNumber, $request->user('admin')), 'COD order confirmed.');
    }

    public function processing(Request $request, string $orderNumber): RedirectResponse|JsonResponse
    {
        return $this->act($request, fn () => $this->orders->startProcessing($orderNumber, $request->user('admin')), 'Order moved to processing.');
    }

    public function cancel(ReasonRequest $request, string $orderNumber): RedirectResponse|JsonResponse
    {
        return $this->act($request, fn () => $this->orders->cancel($orderNumber, $request->user('admin'), $request->validated('reason')), 'Order cancelled.');
    }

    public function collection(CodCollectionRequest $request, string $orderNumber): RedirectResponse|JsonResponse
    {
        $outcome = $request->validated('outcome');

        return $this->act($request, fn () => $this->orders->resolveCollection(
            $orderNumber, $request->user('admin'), $outcome, $request->validated('reason'),
        ), $outcome === 'COLLECTED' ? 'Marked as collected.' : 'Marked as not recoverable.');
    }

    public function update(UpdateOrderRequest $request, string $orderNumber): RedirectResponse|JsonResponse
    {
        return $this->act($request, fn () => $this->orders->update($orderNumber, $request->user('admin'), $request->changes()), 'Order details saved.');
    }

    /**
     * Runs one action. For a browser a refused rule becomes a message on the order page; for JSON the exception
     * continues to the standard error response.
     */
    private function act(Request $request, Closure $work, string $message): RedirectResponse|JsonResponse
    {
        try {
            /** @var Order $order */
            $order = $work();
        } catch (AppException $e) {
            if ($request->expectsJson()) {
                throw $e;
            }
            $back = back()->withInput();

            return $e instanceof ValidationFailed
                ? $back->withErrors($this->fieldErrors($e))
                : $back->withErrors(['catalogue' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return ApiResponse::ok([
                'orderNumber' => $order->order_number,
                'orderStatus' => $order->order_status->value,
                'paymentStatus' => $order->payment_status->value,
            ]);
        }

        return back()->with('status', $message);
    }

    /** @return array<string, list<string>> */
    private function fieldErrors(ValidationFailed $e): array
    {
        $errors = [];
        foreach ($e->details() as $detail) {
            $errors[$detail['field']][] = $detail['message'];
        }

        return $errors ?: ['catalogue' => [$e->getMessage()]];
    }

    /** @param array<string, mixed> $detail */
    private function summary(array $detail): array
    {
        /** @var Order $order */
        $order = $detail['order'];

        return [
            'orderNumber' => $order->order_number,
            'orderStatus' => $order->order_status->value,
            'paymentStatus' => $order->payment_status->value,
            'shipmentStatus' => $detail['shipmentStatus']->value,
            'paymentMethod' => $order->payment_method->value,
            'isGuestOrder' => $detail['isGuest'],
            'hasCodCollectionDiscrepancy' => $detail['hasDiscrepancy'],
            'totalAmount' => $order->total_amount,
            'appliedCoupon' => $order->coupon_code === null ? null : [
                'code' => $order->coupon_code,
                'discountType' => $order->discount_type?->value,
                'discountAmount' => $order->discount_amount,
                'eligibleSubtotal' => $order->eligible_subtotal,
            ],
            'allowedActions' => $detail['allowedActions'],
        ];
    }
}
