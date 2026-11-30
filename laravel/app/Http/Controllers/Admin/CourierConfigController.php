<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\AppException;
use App\Exceptions\ValidationFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Shipments\UpdateCourierConfigRequest;
use App\Services\Courier\CourierConfigService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Courier registry settings (spec 14, `courier.manage`). Distinct from `courier.select` (06-rbac §5.16): a default
 * Manager can pick a courier per order but cannot reconfigure a provider. Credentials are never shown or accepted.
 */
final class CourierConfigController extends Controller
{
    public function __construct(private readonly CourierConfigService $config) {}

    /** The settings page. */
    public function page(): View
    {
        return view('admin.settings.couriers', ['couriers' => $this->config->list()]);
    }

    /** GET /admin/courier-config */
    public function index(): JsonResponse
    {
        return ApiResponse::ok($this->config->list());
    }

    /** PATCH /admin/courier-config/{code} */
    public function update(UpdateCourierConfigRequest $request, string $code): RedirectResponse|JsonResponse
    {
        try {
            $view = $this->config->update($code, $request->changes(), $request->user('admin'));
        } catch (AppException $e) {
            if ($request->expectsJson()) {
                throw $e;
            }
            $errors = $e instanceof ValidationFailed && $e->details() !== []
                ? collect($e->details())->groupBy('field')->map(fn ($d) => $d->pluck('message')->all())->all()
                : ['catalogue' => [$e->getMessage()]];

            return back()->withErrors($errors)->withInput();
        }

        return $request->expectsJson() ? ApiResponse::ok($view) : back()->with('status', "{$view['name']} settings saved.");
    }
}
