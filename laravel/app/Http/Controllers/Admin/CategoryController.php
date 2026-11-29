<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\Catalogue\CategoryListRequest;
use App\Http\Requests\Admin\Catalogue\StoreCategoryRequest;
use App\Http\Requests\Admin\Catalogue\UpdateCategoryRequest;
use App\Services\Catalogue\CategoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Category pages. Every route carries can:category.manage; the service enforces the rules and audits. */
final class CategoryController extends CatalogueController
{
    public function __construct(private readonly CategoryService $categories) {}

    public function index(CategoryListRequest $request): View
    {
        return view('admin.catalogue.categories', [
            'categories' => $this->categories->paginateTree($request->pageSize(), $request->page())->withQueryString(),
            'parents' => $this->categories->options()->whereNull('parent_id')->values(),
        ]);
    }

    public function store(StoreCategoryRequest $request): RedirectResponse
    {
        return $this->done(fn () => $this->categories->create($request->user('admin'), $request->validated()), 'Category created.', route('admin.catalogue.categories.index'));
    }

    public function update(UpdateCategoryRequest $request, string $category): RedirectResponse
    {
        return $this->done(fn () => $this->categories->update($request->user('admin'), $category, $request->changes()), 'Category saved.');
    }

    public function destroy(Request $request, string $category): RedirectResponse
    {
        return $this->done(fn () => $this->categories->delete($request->user('admin'), $category), 'Category deleted.', route('admin.catalogue.categories.index'));
    }
}
