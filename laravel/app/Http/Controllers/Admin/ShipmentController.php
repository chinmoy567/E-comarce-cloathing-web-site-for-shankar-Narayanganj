<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\AppException;
use App\Exceptions\ValidationFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Shipments\ChangeCourierRequest;
use App\Http\Requests\Admin\Shipments\CourierCallHistoryRequest;
use App\Http\Requests\Admin\Shipments\CreateShipmentRequest;
use App\Http\Requests\Admin\Shipments\LinkParcelRequest;
use App\Http\Requests\Admin\Shipments\RetryShipmentRequest;
use App\Models\CourierRequest;
use App\Models\Shipment;
use App\Services\Courier\ShipmentService;
use App\Services\Courier\ShipmentViewBuilder;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Courier selection and shipment creation from the order panel (spec 14, 04-courier §4.1 to §4.5, §4.11). Each route
 * carries its own can:<permission> middleware. No method here writes a status: every action calls ShipmentService,
 * which calls OrderStateMachine. The browser never talks to a courier (§4.8).
 *
 * A refused rule goes back to the order page as a message for a browser, and stays the standard JSON error for a client
 * that asks for JSON.
 */
final class ShipmentController extends Controller
{
    public function __construct(
        private readonly ShipmentService $shipments,
        private readonly ShipmentViewBuilder $views,
    ) {}

    /** GET /admin/couriers: enabled couriers in display order. The list is data (§4.9). */
    public function couriers(): JsonResponse
    {
        return ApiResponse::ok($this->views->courierOptions());
    }

    /** GET /admin/orders/{orderNumber}/shipment */
    public function show(Request $request, string $orderNumber): JsonResponse
    {
        return ApiResponse::ok($this->views->build($this->shipments->findOrder($orderNumber), $request->user('admin')));
    }

    public function store(CreateShipmentRequest $request, string $orderNumber): RedirectResponse|JsonResponse
    {
        return $this->act($request, $orderNumber, fn () => $this->shipments->create($orderNumber, $request->validated('courierCode'), $request->user('admin')), 'Shipment created.');
    }

    public function retry(RetryShipmentRequest $request, string $orderNumber): RedirectResponse|JsonResponse
    {
        return $this->act($request, $orderNumber, fn () => $this->shipments->retry($orderNumber, $request->user('admin'), $request->confirmed()), 'Shipment created.');
    }

    public function changeCourier(ChangeCourierRequest $request, string $orderNumber): RedirectResponse|JsonResponse
    {
        return $this->act($request, $orderNumber, fn () => $this->shipments->changeCourier($orderNumber, $request->validated('courierCode'), $request->user('admin'), $request->confirmed()), 'Shipment created with the new courier.');
    }

    public function link(LinkParcelRequest $request, string $orderNumber): RedirectResponse|JsonResponse
    {
        return $this->act($request, $orderNumber, fn () => $this->shipments->linkExistingParcel($orderNumber, $request->validated('courierOrderId'), $request->user('admin')), 'Parcel linked to this order.');
    }

    public function markShipped(Request $request, string $orderNumber): RedirectResponse|JsonResponse
    {
        return $this->act($request, $orderNumber, fn () => $this->shipments->markShipped($orderNumber, $request->user('admin')), 'Marked as shipped.');
    }

    /** GET /admin/orders/{orderNumber}/shipment/requests: the call history, never the digest and never customer data. */
    public function requests(CourierCallHistoryRequest $request, string $orderNumber): JsonResponse
    {
        $order = $this->shipments->findOrder($orderNumber);
        $shipment = Shipment::query()->where('order_id', $order->id)->first();

        $page = CourierRequest::query()
            ->where('shipment_id', $shipment?->id ?? '')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($request->pageSize(), ['*'], 'page', $request->page());

        return ApiResponse::paginated($page, fn (CourierRequest $r) => [
            'operation' => $r->operation->value,
            'succeeded' => $r->succeeded,
            'httpStatus' => $r->http_status,
            'durationMs' => $r->duration_ms,
            'errorMessage' => $r->error_message,
            'createdAt' => $r->created_at->toIso8601String(),
        ]);
    }

    /**
     * Runs one action. For a browser a refused rule becomes a message on the order page; for JSON the exception
     * continues to the standard error response.
     */
    private function act(Request $request, string $orderNumber, Closure $work, string $message): RedirectResponse|JsonResponse
    {
        try {
            $work();
        } catch (AppException $e) {
            if ($request->expectsJson()) {
                throw $e;
            }

            $errors = $e instanceof ValidationFailed && $e->details() !== []
                ? collect($e->details())->groupBy('field')->map(fn ($d) => $d->pluck('message')->all())->all()
                : ['catalogue' => [$e->getMessage()]];

            return redirect()->route('admin.orders.show', $orderNumber)->withErrors($errors)->withInput();
        }

        if ($request->expectsJson()) {
            return ApiResponse::ok($this->views->build($this->shipments->findOrder($orderNumber), $request->user('admin')));
        }

        return redirect()->route('admin.orders.show', $orderNumber)->with('status', $message);
    }
}
