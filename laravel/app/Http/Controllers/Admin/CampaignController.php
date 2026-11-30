<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Cms\CmsListRequest;
use App\Http\Requests\Admin\Cms\StoreCampaignRequest;
use App\Http\Requests\Admin\Cms\SyncAttachmentRequest;
use App\Http\Requests\Admin\Cms\UpdateCampaignRequest;
use App\Models\Campaign;
use App\Models\Category;
use App\Services\Cms\CampaignService;
use App\Services\Cms\CmsLookupService;
use App\Services\Cms\CmsPresenter;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Campaigns (13-homepage-cms §13.7, §13.12). Every route carries can:cms.manage. */
final class CampaignController extends Controller
{
    public function __construct(
        private readonly CampaignService $campaigns,
        private readonly CmsLookupService $lookups,
    ) {}

    /** The campaigns page, and the same list as JSON (GET /admin/campaigns). */
    public function index(CmsListRequest $request): View|JsonResponse
    {
        $now = CarbonImmutable::now();
        $page = $this->campaigns->paginate($request->pageSize(), $request->page());

        if ($request->expectsJson()) {
            return ApiResponse::paginated($page, fn (Campaign $c) => CmsPresenter::campaign($c, $now));
        }

        return view('admin.content.campaigns.index', [
            'campaigns' => $page->withQueryString(),
            'now' => $now,
        ]);
    }

    public function create(): View
    {
        return view('admin.content.campaigns.form', $this->formData(null));
    }

    public function edit(string $campaign): View
    {
        return view('admin.content.campaigns.form', $this->formData($this->campaigns->find($campaign)));
    }

    public function show(string $campaign): JsonResponse
    {
        return ApiResponse::ok(CmsPresenter::campaign($this->campaigns->find($campaign), CarbonImmutable::now()));
    }

    public function store(StoreCampaignRequest $request): JsonResponse|RedirectResponse
    {
        $created = $this->campaigns->create($request->user('admin'), $request->campaignData());

        return $request->expectsJson()
            ? ApiResponse::ok(CmsPresenter::campaign($created, CarbonImmutable::now()), 201)
            : redirect()->route('admin.content.campaigns.edit', $created->id)->with('status', 'Campaign created.');
    }

    public function update(UpdateCampaignRequest $request, string $campaign): JsonResponse|RedirectResponse
    {
        $updated = $this->campaigns->update($request->user('admin'), $campaign, $request->campaignData());

        return $request->expectsJson()
            ? ApiResponse::ok(CmsPresenter::campaign($updated, CarbonImmutable::now()))
            : back()->with('status', 'Campaign saved.');
    }

    public function destroy(Request $request, string $campaign): JsonResponse|RedirectResponse
    {
        $this->campaigns->delete($request->user('admin'), $campaign);

        return $request->expectsJson()
            ? ApiResponse::ok(['deleted' => true])
            : redirect()->route('admin.content.campaigns.index')->with('status', 'Campaign deleted. Its sections were kept.');
    }

    public function products(string $campaign): JsonResponse
    {
        return ApiResponse::ok($this->lookups->productsById($this->attachedIds('campaign_products', 'product_id', $campaign)));
    }

    public function categories(string $campaign): JsonResponse
    {
        return ApiResponse::ok($this->lookups->categoriesById($this->attachedIds('campaign_categories', 'category_id', $campaign)));
    }

    public function syncProducts(SyncAttachmentRequest $request, string $campaign): JsonResponse|RedirectResponse
    {
        $this->campaigns->syncProducts($request->user('admin'), $campaign, $request->ids('product_ids'));

        return $request->expectsJson() ? ApiResponse::ok(['saved' => true]) : back()->with('status', 'Products saved.');
    }

    public function syncCategories(SyncAttachmentRequest $request, string $campaign): JsonResponse|RedirectResponse
    {
        $this->campaigns->syncCategories($request->user('admin'), $campaign, $request->ids('category_ids'));

        return $request->expectsJson() ? ApiResponse::ok(['saved' => true]) : back()->with('status', 'Categories saved.');
    }

    /** @return array<string, mixed> */
    private function formData(?Campaign $campaign): array
    {
        return [
            'campaign' => $campaign,
            'display' => $campaign ? CampaignService::displayStatus($campaign) : null,
            'categories' => Category::query()->orderBy('display_order')->orderBy('name')->get(['id', 'name', 'slug', 'parent_id']),
            'selectedProducts' => $campaign ? $this->lookups->productsById($this->attachedIds('campaign_products', 'product_id', $campaign->id)) : [],
            'selectedCategories' => $campaign ? $this->lookups->categoriesById($this->attachedIds('campaign_categories', 'category_id', $campaign->id)) : [],
        ];
    }

    /** @return list<string> */
    private function attachedIds(string $table, string $column, string $id): array
    {
        $this->campaigns->find($id); // 404 for an unknown campaign

        return DB::table($table)->where('campaign_id', $id)->orderBy('display_order')->pluck($column)->all();
    }
}
