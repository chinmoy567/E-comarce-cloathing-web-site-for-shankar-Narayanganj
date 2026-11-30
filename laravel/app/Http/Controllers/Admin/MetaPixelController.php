<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\AppException;
use App\Exceptions\ValidationFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Meta\StoreMetaPixelRequest;
use App\Http\Requests\Admin\Meta\UpdateMetaPixelRequest;
use App\Services\Meta\MetaPixelService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Admin > Settings > Meta Tracking (spec 18, `system.configure`, Admin only by default). The client adds their own Pixel
 * ID and Conversions API token here. The token is write-only: it is encrypted on save and never shown again.
 */
final class MetaPixelController extends Controller
{
    public function __construct(private readonly MetaPixelService $pixels) {}

    public function index(): View
    {
        return view('admin.settings.meta-tracking', $this->pixels->overview());
    }

    public function store(StoreMetaPixelRequest $request): RedirectResponse|JsonResponse
    {
        $data = $request->validated();
        $data['isEnabled'] = $request->boolean('isEnabled', true);

        return $this->respond($request, fn () => $this->pixels->create($request->user('admin'), $data), 'Pixel added.');
    }

    public function update(UpdateMetaPixelRequest $request, string $pixel): RedirectResponse|JsonResponse
    {
        $data = $request->validated();
        if ($request->has('isEnabled')) {
            $data['isEnabled'] = $request->boolean('isEnabled');
        }

        return $this->respond($request, fn () => $this->pixels->update($request->user('admin'), $pixel, $data), 'Pixel saved.');
    }

    public function destroy(Request $request, string $pixel): RedirectResponse|JsonResponse
    {
        return $this->respond($request, fn () => $this->pixels->delete($request->user('admin'), $pixel), 'Pixel removed.');
    }

    public function testEvent(Request $request, string $pixel): RedirectResponse|JsonResponse
    {
        try {
            $result = $this->pixels->sendTestEvent($request->user('admin'), $pixel, $request->ip(), $request->userAgent());
        } catch (AppException $e) {
            return $this->failed($request, $e);
        }

        if ($request->expectsJson()) {
            return ApiResponse::ok($result);
        }

        return $result['status'] === 'SENT'
            ? back()->with('status', $result['testEventCodeUsed']
                ? 'Test event sent. Open Events Manager, then Test events, to see it.'
                : 'Test event sent. This pixel has no test event code, so it counts as a real PageView.')
            : back()->withErrors(['test' => 'Meta did not accept the test event'.($result['httpStatus'] ? ' (HTTP '.$result['httpStatus'].')' : '').'. '.(string) $result['errorMessage']]);
    }

    private function respond(Request $request, callable $action, string $done): RedirectResponse|JsonResponse
    {
        try {
            $result = $action();
        } catch (AppException $e) {
            return $this->failed($request, $e);
        }

        if ($request->expectsJson()) {
            return ApiResponse::ok($result instanceof \App\Models\MetaPixel ? $this->pixels->view($result) : ['ok' => true]);
        }

        return back()->with('status', $done);
    }

    private function failed(Request $request, AppException $e): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            throw $e;
        }
        $errors = $e instanceof ValidationFailed && $e->details() !== []
            ? collect($e->details())->groupBy('field')->map(fn ($d) => $d->pluck('message')->all())->all()
            : ['meta' => [$e->getMessage()]];

        // The token is never flashed back into the form.
        return back()->withErrors($errors)->withInput($request->except('accessToken'));
    }
}
