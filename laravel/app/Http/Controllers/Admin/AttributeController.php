<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AttributeType;
use App\Http\Requests\Admin\Catalogue\AttributeListRequest;
use App\Http\Requests\Admin\Catalogue\StoreAttributeRequest;
use App\Http\Requests\Admin\Catalogue\StoreAttributeValueRequest;
use App\Services\Catalogue\AttributeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Size, colour and other attribute pages. Every route carries can:product.attribute.manage. */
final class AttributeController extends CatalogueController
{
    public function __construct(private readonly AttributeService $attributes) {}

    public function index(AttributeListRequest $request): View
    {
        return view('admin.catalogue.attributes', [
            'attributes' => $this->attributes->paginate($request->pageSize(), $request->page())->withQueryString(),
            'types' => AttributeType::cases(),
        ]);
    }

    public function store(StoreAttributeRequest $request): RedirectResponse
    {
        return $this->done(fn () => $this->attributes->createAttribute($request->user('admin'), $request->validated()), 'Attribute created.');
    }

    public function storeValue(StoreAttributeValueRequest $request, string $attribute): RedirectResponse
    {
        return $this->done(fn () => $this->attributes->addValue($request->user('admin'), $attribute, $request->validated('value'), (int) ($request->validated('display_order') ?? 0)), 'Value added.');
    }

    public function destroyValue(Request $request, string $attribute, string $value): RedirectResponse
    {
        return $this->done(fn () => $this->attributes->removeValue($request->user('admin'), $attribute, $value), 'Value removed.');
    }
}
