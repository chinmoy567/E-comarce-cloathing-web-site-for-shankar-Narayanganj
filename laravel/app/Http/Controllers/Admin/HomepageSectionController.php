<?php

namespace App\Http\Controllers\Admin;

use App\Enums\SectionType;
use App\Exceptions\Conflict;
use App\Exceptions\ValidationFailed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Cms\CmsListRequest;
use App\Http\Requests\Admin\Cms\ReorderSectionsRequest;
use App\Http\Requests\Admin\Cms\StoreSectionRequest;
use App\Http\Requests\Admin\Cms\SyncAttachmentRequest;
use App\Http\Requests\Admin\Cms\UpdateSectionRequest;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\HomepageSection;
use App\Services\Cms\CmsLookupService;
use App\Services\Cms\CmsPresenter;
use App\Services\Cms\HomepageSectionService;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The Homepage Builder (13-homepage-cms §13.12). Every route carries can:cms.manage; the pages and the JSON
 * endpoints share these methods. No method here writes a status or an order directly: it all goes through
 * HomepageSectionService, which audits and clears the cached homepage.
 */
final class HomepageSectionController extends Controller
{
    public function __construct(
        private readonly HomepageSectionService $sections,
        private readonly CmsLookupService $lookups,
    ) {}

    /** The builder page, and the same list as JSON (GET /admin/homepage/sections). */
    public function index(CmsListRequest $request): View|JsonResponse
    {
        $now = CarbonImmutable::now();
        $page = HomepageSection::query()->with('campaign')->orderBy('display_order')->orderBy('id')
            ->paginate($request->pageSize(), ['*'], 'page', $request->page());

        if ($request->expectsJson()) {
            return ApiResponse::paginated($page, fn (HomepageSection $s) => CmsPresenter::section($s, $now));
        }

        return view('admin.content.homepage.index', [
            'rows' => collect($page->items())->map(fn (HomepageSection $s) => ['model' => $s, 'display' => CmsPresenter::section($s, $now)['displayStatus']]),
            'orderedIds' => HomepageSection::query()->orderBy('display_order')->orderBy('id')->pluck('id')->all(),
            'limit' => HomepageSectionService::MAX_SECTIONS,
            'page' => $page,
        ]);
    }

    public function create(Request $request): View
    {
        $type = SectionType::tryFrom((string) $request->query('type'));

        return view('admin.content.homepage.form', $this->formData(null, $type));
    }

    public function edit(string $section): View
    {
        $model = $this->sections->find($section);

        return view('admin.content.homepage.form', $this->formData($model, $model->section_type));
    }

    /** GET /admin/homepage/sections/{section} (JSON). */
    public function show(string $section): JsonResponse
    {
        return ApiResponse::ok(CmsPresenter::section($this->sections->find($section), CarbonImmutable::now()));
    }

    public function store(StoreSectionRequest $request): JsonResponse|RedirectResponse
    {
        $created = $this->attempt($request, fn () => $this->sections->create($request->user('admin'), $request->sectionData()));
        if ($created instanceof RedirectResponse) {
            return $created;
        }

        return $request->expectsJson()
            ? ApiResponse::ok(CmsPresenter::section($created, CarbonImmutable::now()), 201)
            : redirect()->route('admin.content.homepage.edit', $created->id)->with('status', 'Section created. Add its content below, then publish it.');
    }

    public function update(UpdateSectionRequest $request, string $section): JsonResponse|RedirectResponse
    {
        $updated = $this->attempt($request, fn () => $this->sections->update($request->user('admin'), $section, $request->sectionData()));
        if ($updated instanceof RedirectResponse) {
            return $updated;
        }

        return $request->expectsJson()
            ? ApiResponse::ok(CmsPresenter::section($updated, CarbonImmutable::now()))
            : back()->with('status', array_values(array_diff(array_keys($request->all()), ['_token', '_method'])) === ['status']
                ? $this->statusMessage($updated->status->value)
                : 'Section saved.');
    }

    public function destroy(Request $request, string $section): JsonResponse|RedirectResponse
    {
        $this->sections->delete($request->user('admin'), $section);

        return $request->expectsJson()
            ? ApiResponse::ok(['deleted' => true])
            : redirect()->route('admin.content.homepage.index')->with('status', 'Section deleted.');
    }

    public function reorder(ReorderSectionsRequest $request): JsonResponse|RedirectResponse
    {
        $failed = $this->attempt($request, fn () => $this->sections->reorder($request->user('admin'), $request->sectionIds()));
        if ($failed instanceof RedirectResponse) {
            return $failed;
        }

        return $request->expectsJson()
            ? ApiResponse::ok(['reordered' => true])
            : back()->with('status', 'Order saved.');
    }

    public function products(string $section): JsonResponse
    {
        return ApiResponse::ok($this->lookups->productsById($this->attachedIds('homepage_section_products', 'section_id', 'product_id', $section)));
    }

    public function categories(string $section): JsonResponse
    {
        return ApiResponse::ok($this->lookups->categoriesById($this->attachedIds('homepage_section_categories', 'section_id', 'category_id', $section)));
    }

    public function syncProducts(SyncAttachmentRequest $request, string $section): JsonResponse|RedirectResponse
    {
        $failed = $this->attempt($request, fn () => $this->sections->syncProducts($request->user('admin'), $section, $request->ids('product_ids')));
        if ($failed instanceof RedirectResponse) {
            return $failed;
        }

        return $request->expectsJson() ? ApiResponse::ok(['saved' => true]) : back()->with('status', 'Products saved.');
    }

    public function syncCategories(SyncAttachmentRequest $request, string $section): JsonResponse|RedirectResponse
    {
        $failed = $this->attempt($request, fn () => $this->sections->syncCategories($request->user('admin'), $section, $request->ids('category_ids')));
        if ($failed instanceof RedirectResponse) {
            return $failed;
        }

        return $request->expectsJson() ? ApiResponse::ok(['saved' => true]) : back()->with('status', 'Categories saved.');
    }

    // ---- helpers ---------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function formData(?HomepageSection $section, ?SectionType $type): array
    {
        $now = CarbonImmutable::now();

        return [
            'section' => $section,
            'type' => $type,
            'display' => $section ? CmsPresenter::section($section, $now)['displayStatus'] : null,
            'campaigns' => Campaign::query()->orderBy('name')->get(['id', 'name']),
            'categories' => Category::query()->orderBy('display_order')->orderBy('name')->get(['id', 'name', 'slug', 'parent_id']),
            'selectedProducts' => $section ? $this->lookups->productsById($this->attachedIds('homepage_section_products', 'section_id', 'product_id', $section->id)) : [],
            'selectedCategories' => $section ? $this->lookups->categoriesById($this->attachedIds('homepage_section_categories', 'section_id', 'category_id', $section->id)) : [],
        ];
    }

    /** @return list<string> */
    private function attachedIds(string $table, string $owner, string $column, string $id): array
    {
        $this->sections->find($id); // 404 for an unknown section

        return DB::table($table)->where($owner, $id)->orderBy('display_order')->pluck($column)->all();
    }

    /**
     * Runs a service call. A refused business rule (the 100-section cap, a stale reorder list) goes back to the page
     * as a message on a form; on the JSON surface it keeps its own code and status.
     */
    private function attempt(Request $request, Closure $work): mixed
    {
        try {
            return $work();
        } catch (Conflict|ValidationFailed $e) {
            if ($request->expectsJson()) {
                throw $e;
            }
            $errors = [];
            foreach ($e->details() as $detail) {
                $errors[$detail['field']] = $detail['message'];
            }

            return back()->withInput()->withErrors($errors !== [] ? $errors : ['catalogue' => $e->getMessage()]);
        }
    }

    private function statusMessage(string $status): string
    {
        return match ($status) {
            'ACTIVE' => 'Section is published.',
            'DISABLED' => 'Section is disabled.',
            default => 'Section saved.',
        };
    }
}
