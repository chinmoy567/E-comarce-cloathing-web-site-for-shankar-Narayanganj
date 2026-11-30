<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\Conflict;
use App\Exceptions\ValidationFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Shipping\AssignDistrictRequest;
use App\Http\Requests\Admin\Shipping\CreateRateRequest;
use App\Http\Requests\Admin\Shipping\ShippingListRequest;
use App\Http\Requests\Admin\Shipping\StoreZoneRequest;
use App\Http\Requests\Admin\Shipping\UpdateZoneRequest;
use App\Services\Shipping\ShippingZoneService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Settings / Shipping (spec 21). Every route carries can:system.configure: a Manager without it cannot change what
 * customers are charged. There is no delete route for a zone, a district or a rate: a rate is superseded by a newer
 * one, and a district is removed by editing the zone's list.
 */
final class ShippingController extends Controller
{
    public function __construct(private readonly ShippingZoneService $zones) {}

    public function index(ShippingListRequest $request): View
    {
        return view('admin.shipping.index', [
            'zones' => $this->zones->listZones(),
            'unmatched' => $this->zones->unmatched($request->pageSize(), $request->page())->withQueryString(),
        ]);
    }

    public function create(): View
    {
        return view('admin.shipping.create');
    }

    public function store(StoreZoneRequest $request): RedirectResponse
    {
        try {
            $zone = $this->zones->createZone($request->user('admin'), $request->zoneData());
        } catch (Conflict|ValidationFailed $e) {
            return $this->refuse($e);
        }

        return redirect()->route('admin.shipping.show', $zone->id)->with('status', 'Zone created.');
    }

    public function show(ShippingListRequest $request, string $zone): View
    {
        $model = $this->zones->find($zone);

        return view('admin.shipping.show', [
            'zone' => $model,
            'districts' => collect($this->zones->listZones())->first(fn ($z) => $z['zone']->id === $model->id)['districts'],
            'rate' => $this->zones->currentRate($model->id),
            'rates' => $this->zones->rates($model->id, $request->pageSize(), $request->page())->withQueryString(),
        ]);
    }

    public function update(UpdateZoneRequest $request, string $zone): RedirectResponse
    {
        return $this->done(fn () => $this->zones->updateZone($request->user('admin'), $zone, $request->zoneData()), 'Zone saved.');
    }

    public function assignDistrict(AssignDistrictRequest $request): RedirectResponse
    {
        $v = $request->validated();

        return $this->done(fn () => $this->zones->addDistrict($request->user('admin'), $v['zone_id'], $v['district'], (bool) ($v['metro_only'] ?? false)), '"'.$v['district'].'" is now assigned to a zone.');
    }

    public function makeDefault(Request $request, string $zone): RedirectResponse
    {
        return $this->done(fn () => $this->zones->makeDefault($request->user('admin'), $zone), 'This zone is now the default. It is used for every district that is not listed in another zone.');
    }

    public function storeRate(CreateRateRequest $request, string $zone): RedirectResponse
    {
        return $this->done(fn () => $this->zones->createRate($request->user('admin'), $zone, $request->rate()), 'Rate updated. New orders are charged this from now on. Existing orders are not affected.');
    }

    private function done(Closure $work, string $message): RedirectResponse
    {
        try {
            $work();
        } catch (Conflict|ValidationFailed $e) {
            return $this->refuse($e);
        }

        return back()->with('status', $message);
    }

    /** A refused rule goes back to the form: field messages where the service names a field, else a page-level one. */
    private function refuse(Conflict|ValidationFailed $e): RedirectResponse
    {
        $errors = [];
        foreach ($e->details() as $detail) {
            $errors[$detail['field']] = $detail['message'];
        }

        return back()->withInput()->withErrors($errors !== [] ? $errors : ['catalogue' => $e->getMessage()]);
    }
}
