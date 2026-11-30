<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CouponStatus;
use App\Exceptions\Conflict;
use App\Http\Requests\Admin\Coupons\CouponListRequest;
use App\Http\Requests\Admin\Coupons\CouponStatusRequest;
use App\Http\Requests\Admin\Coupons\CouponUsageListRequest;
use App\Http\Requests\Admin\Coupons\StoreCouponRequest;
use App\Http\Requests\Admin\Coupons\UpdateCouponRequest;
use App\Services\Audit\AuditLogger;
use App\Services\Coupons\CouponService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Marketing / Discounts / Coupons (10-coupon §8.2, §8.29, §8.30). Each route carries its own can:coupon.* key;
 * activate/deactivate is its own route because it has its own permission row (06-rbac §5.18).
 */
final class CouponController extends CatalogueController
{
    public function __construct(
        private readonly CouponService $coupons,
        private readonly AuditLogger $audit,
    ) {}

    public function index(CouponListRequest $request): View
    {
        $filters = $request->filterValues();

        return view('admin.coupons.index', [
            'coupons' => $this->coupons->paginate($filters, $request->pageSize(), $request->page())->withQueryString(),
            'filters' => $filters,
            'statuses' => CouponListRequest::STATUSES,
        ]);
    }

    public function create(): View
    {
        return view('admin.coupons.create');
    }

    public function store(StoreCouponRequest $request): RedirectResponse
    {
        try {
            $coupon = $this->coupons->create($request->user('admin'), $request->couponData());
        } catch (Conflict $e) { // COUPON_CODE_EXISTS
            return back()->withInput()->withErrors(['code' => $e->getMessage()]);
        }

        return redirect()->route('admin.coupons.show', $coupon->id)->with('status', 'Coupon created as a draft. Activate it when it is ready.');
    }

    public function show(string $coupon): View
    {
        $model = $this->coupons->find($coupon);

        return view('admin.coupons.show', [
            'coupon' => $model,
            'distinctCustomers' => $this->coupons->distinctCustomers($coupon),
            'history' => $this->audit->forEntity('coupon', $coupon, 10),
        ]);
    }

    public function update(UpdateCouponRequest $request, string $coupon): RedirectResponse
    {
        try {
            $this->coupons->update($request->user('admin'), $coupon, $request->couponData());
        } catch (Conflict $e) {
            $field = $e->clientCode() === 'COUPON_CODE_EXISTS' ? 'code' : 'catalogue';

            return back()->withInput()->withErrors([$field => $e->getMessage()]);
        }

        return back()->with('status', 'Coupon saved.');
    }

    public function status(CouponStatusRequest $request, string $coupon): RedirectResponse
    {
        $status = $request->status();

        return $this->done(
            fn () => $this->coupons->setStatus($request->user('admin'), $coupon, $status),
            $status === CouponStatus::ACTIVE ? 'Coupon activated.' : 'Coupon deactivated.',
        );
    }

    /** An unused coupon is deleted; a used one is archived instead (§8.9). */
    public function destroy(Request $request, string $coupon): RedirectResponse
    {
        $outcome = $this->coupons->deleteOrArchive($request->user('admin'), $coupon);

        return $outcome === 'deleted'
            ? redirect()->route('admin.coupons.index')->with('status', 'Coupon deleted.')
            : redirect()->route('admin.coupons.show', $coupon)->with('status', 'This coupon has been used, so it was archived instead of deleted. Past orders keep their record, and customers can no longer use it.');
    }

    public function usages(CouponUsageListRequest $request, string $coupon): View
    {
        return view('admin.coupons.usages', [
            'coupon' => $this->coupons->find($coupon),
            'usages' => $this->coupons->usages($coupon, $request->pageSize(), $request->page())->withQueryString(),
        ]);
    }
}
