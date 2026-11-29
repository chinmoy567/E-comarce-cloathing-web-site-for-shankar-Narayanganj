@extends('layouts.admin')

@section('title', $product->name)

@php
    $active = $product->status->value === 'ACTIVE';
    $input = 'mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none';
    $label = 'block text-xs font-semibold text-text-primary';
@endphp

@section('content')
    <a href="{{ route('admin.catalogue.products.index') }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-primary hover:underline">&larr; Products</a>
    <div class="flex flex-wrap items-center gap-sm">
        <h1 class="text-2xl font-bold text-text-primary">{{ $product->name }}</h1>
        <span class="text-sm font-semibold {{ $active ? 'text-accent' : 'text-text-secondary' }}">{{ $active ? 'Active' : 'Inactive (hidden)' }}</span>
        @if ($product->is_featured)<span class="text-sm font-semibold text-info">Featured</span>@endif
        @if ($product->isOutOfStock())<span class="text-sm font-semibold text-error">Out of stock</span>@endif
    </div>
    <p class="mt-xs text-sm text-text-secondary">Link: /{{ $product->slug }} · {{ $product->totalStock() }} in stock</p>

    <div class="mt-lg space-y-lg">
        {{-- Visibility --}}
        <section class="rounded border border-border bg-white p-lg" aria-labelledby="visibility-heading">
            <h2 id="visibility-heading" class="text-lg font-semibold text-text-primary">Visibility</h2>
            @can('product.visibility.manage')
                <form method="POST" action="{{ route('admin.catalogue.products.visibility', $product->id) }}" x-data="submitOnce" x-on:submit="start" class="mt-sm flex flex-wrap items-end gap-sm">
                    @csrf @method('PATCH')
                    <div>
                        <label for="status" class="{{ $label }}">Customers can see this product</label>
                        <select id="status" name="status" class="{{ $input }} bg-white">
                            <option value="ACTIVE" @selected($active)>Active (visible)</option>
                            <option value="INACTIVE" @selected(! $active)>Inactive (hidden)</option>
                        </select>
                    </div>
                    <div class="w-32"><x-button>Save</x-button></div>
                </form>
            @else
                <p class="mt-sm text-sm text-text-secondary">{{ $active ? 'Active (visible)' : 'Inactive (hidden)' }}. You do not have permission to change this.</p>
            @endcan
        </section>

        {{-- Details --}}
        <section class="rounded border border-border bg-white p-lg" aria-labelledby="details-heading">
            <h2 id="details-heading" class="text-lg font-semibold text-text-primary">Details</h2>
            <form method="POST" action="{{ route('admin.catalogue.products.update', $product->id) }}" x-data="submitOnce" x-on:submit="start" class="mt-sm grid gap-md md:grid-cols-2">
                @csrf @method('PATCH')
                <div class="md:col-span-2"><x-field name="name" label="Name" :value="$product->name" maxlength="200" /></div>
                <div>
                    <label for="category_id" class="{{ $label }}">Category</label>
                    <select id="category_id" name="category_id" required class="{{ $input }} bg-white">
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" @selected(old('category_id', $product->category_id) === $category->id)>{{ $category->parent_id ? '— ' : '' }}{{ $category->name }}{{ $category->status->value === 'ACTIVE' ? '' : ' (inactive)' }}</option>
                        @endforeach
                    </select>
                    @error('category_id')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                    <label class="mt-xs flex min-h-11 items-center gap-sm text-sm text-text-secondary">
                        <input type="checkbox" name="acknowledge_inactive_category" value="1"> Allow an inactive category
                    </label>
                </div>
                <x-field name="sku" label="SKU (optional)" :value="$product->sku" :required="false" maxlength="64" />
                <x-field name="weight_grams" label="Weight in grams (optional)" :value="$product->weight_grams" inputmode="numeric" :required="false" maxlength="7" />
                <label class="flex min-h-11 items-center gap-sm self-end text-sm text-text-primary">
                    <input type="hidden" name="is_featured" value="0"><input type="checkbox" name="is_featured" value="1" @checked(old('is_featured', $product->is_featured))> Featured
                </label>
                <div class="md:col-span-2">
                    <label for="description" class="{{ $label }}">Description (optional)</label>
                    <textarea id="description" name="description" rows="5" maxlength="20000" class="mt-xs block min-h-[120px] w-full rounded border border-border px-md py-sm text-base focus:border-2 focus:border-primary focus:outline-none">{{ old('description', $product->description) }}</textarea>
                    @error('description')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                </div>
                <div class="md:w-48"><x-button>Save details</x-button></div>
            </form>
        </section>

        {{-- Price --}}
        <section class="rounded border border-border bg-white p-lg" aria-labelledby="price-heading">
            <h2 id="price-heading" class="text-lg font-semibold text-text-primary">Price</h2>
            @can('product.price.manage')
                <form method="POST" action="{{ route('admin.catalogue.products.price', $product->id) }}" x-data="submitOnce" x-on:submit="start" class="mt-sm grid gap-md md:grid-cols-3">
                    @csrf @method('PATCH')
                    <x-field name="base_price" label="Price (৳)" :value="$product->base_price" inputmode="decimal" maxlength="13" />
                    <x-field name="compare_at_price" label="Compare-at price (৳, optional)" :value="$product->compare_at_price" inputmode="decimal" :required="false" maxlength="13" hint="The old price shown crossed out." />
                    <div class="self-end"><x-button>Save price</x-button></div>
                </form>
            @else
                <p class="mt-sm text-sm text-text-secondary">৳ {{ number_format((float) $product->base_price, 2) }}. You do not have permission to change prices.</p>
            @endcan
        </section>

        {{-- Variants and stock --}}
        <section class="rounded border border-border bg-white p-lg" aria-labelledby="variants-heading">
            <h2 id="variants-heading" class="text-lg font-semibold text-text-primary">Variants and stock</h2>
            <ul class="mt-sm space-y-md">
                @foreach ($product->variants as $variant)
                    @php($label2 = $variant->attributeValues->map(fn ($v) => $v->value)->implode(' / ') ?: 'Default')
                    <li class="rounded border border-border p-md" data-testid="variant-row">
                        <p class="font-semibold text-text-primary">{{ $label2 }}
                            <span class="ml-sm text-sm font-normal text-text-secondary">{{ $variant->stock_quantity }} in stock{{ $variant->is_active ? '' : ' · retired' }}</span>
                            @if ($variant->is_active && $variant->stock_quantity <= $variant->low_stock_threshold)<span class="ml-sm text-xs font-semibold text-warning">Low stock</span>@endif
                        </p>

                        @can('inventory.manage')
                            <form method="POST" action="{{ route('admin.catalogue.variants.stock', $variant->id) }}" x-data="submitOnce" x-on:submit="start" class="mt-sm grid gap-sm md:grid-cols-4 md:items-end">
                                @csrf @method('PATCH')
                                <div>
                                    <label for="stock-{{ $variant->id }}" class="{{ $label }}">Stock</label>
                                    <input id="stock-{{ $variant->id }}" name="stock_quantity" type="number" min="0" max="1000000" inputmode="numeric" required value="{{ $variant->stock_quantity }}" class="{{ $input }}">
                                </div>
                                <div class="md:col-span-2">
                                    <label for="reason-{{ $variant->id }}" class="{{ $label }}">Reason (kept in the audit log)</label>
                                    <input id="reason-{{ $variant->id }}" name="reason" maxlength="500" required placeholder="e.g. New delivery, recount" class="{{ $input }}">
                                </div>
                                <div><x-button>Save stock</x-button></div>
                            </form>
                        @endcan

                        @can('product.variant.manage')
                            <details class="mt-sm">
                                <summary class="inline-flex min-h-11 cursor-pointer items-center font-semibold text-primary">Edit variant</summary>
                                <form method="POST" action="{{ route('admin.catalogue.variants.update', $variant->id) }}" x-data="submitOnce" x-on:submit="start" class="mt-sm grid gap-sm md:grid-cols-3">
                                    @csrf @method('PATCH')
                                    @php($selected = $variant->attributeValues->pluck('id')->all())
                                    @foreach ($attributeOptions as $attribute)
                                        <div>
                                            <label for="a-{{ $variant->id }}-{{ $attribute->id }}" class="{{ $label }}">{{ $attribute->name }}</label>
                                            <select id="a-{{ $variant->id }}-{{ $attribute->id }}" name="attribute_value_ids[]" class="{{ $input }} bg-white">
                                                <option value="">None</option>
                                                @foreach ($attribute->values as $value)
                                                    <option value="{{ $value->id }}" @selected(in_array($value->id, $selected, true))>{{ $value->value }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                    @endforeach
                                    <div>
                                        <label for="sku-{{ $variant->id }}" class="{{ $label }}">SKU (optional)</label>
                                        <input id="sku-{{ $variant->id }}" name="sku" maxlength="64" value="{{ $variant->sku }}" class="{{ $input }}">
                                    </div>
                                    <div>
                                        <label for="low-{{ $variant->id }}" class="{{ $label }}">Low-stock warning at</label>
                                        <input id="low-{{ $variant->id }}" name="low_stock_threshold" type="number" min="0" max="1000000" value="{{ $variant->low_stock_threshold }}" class="{{ $input }}">
                                    </div>
                                    @can('product.price.manage')
                                        <div>
                                            <label for="price-{{ $variant->id }}" class="{{ $label }}">Own price (optional)</label>
                                            <input id="price-{{ $variant->id }}" name="price" inputmode="decimal" value="{{ $variant->price }}" class="{{ $input }}">
                                        </div>
                                    @endcan
                                    <label class="flex min-h-11 items-center gap-sm text-sm text-text-primary">
                                        <input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" @checked($variant->is_active)> On sale (untick to retire)
                                    </label>
                                    <div class="md:col-span-3 md:w-48"><x-button>Save variant</x-button></div>
                                </form>
                                <form method="POST" action="{{ route('admin.catalogue.variants.destroy', $variant->id) }}" x-data="confirmFirst" x-on:submit="ask" data-confirm="Delete the variant {{ $label2 }}? This cannot be undone." class="mt-sm">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="inline-flex min-h-11 items-center rounded border border-error px-lg font-semibold text-error hover:bg-error hover:text-white">Delete variant</button>
                                </form>
                            </details>
                        @endcan
                    </li>
                @endforeach
            </ul>

            @can('product.variant.manage')
                <form method="POST" action="{{ route('admin.catalogue.variants.store', $product->id) }}" x-data="submitOnce" x-on:submit="start" class="mt-lg rounded border border-border bg-surface p-md">
                    @csrf
                    <h3 class="font-semibold text-text-primary">Add a variant</h3>
                    <div class="mt-sm grid gap-sm md:grid-cols-3">
                        @foreach ($attributeOptions as $attribute)
                            <div>
                                <label for="new-attr-{{ $attribute->id }}" class="{{ $label }}">{{ $attribute->name }}</label>
                                <select id="new-attr-{{ $attribute->id }}" name="attribute_value_ids[]" class="{{ $input }} bg-white">
                                    <option value="">None</option>
                                    @foreach ($attribute->values as $value)
                                        <option value="{{ $value->id }}">{{ $value->value }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endforeach
                        <div>
                            <label for="new-stock" class="{{ $label }}">Stock</label>
                            <input id="new-stock" name="stock_quantity" type="number" min="0" max="1000000" inputmode="numeric" required value="0" class="{{ $input }}">
                        </div>
                        <div>
                            <label for="new-sku" class="{{ $label }}">SKU (optional)</label>
                            <input id="new-sku" name="sku" maxlength="64" class="{{ $input }}">
                        </div>
                        @can('product.price.manage')
                            <div>
                                <label for="new-price" class="{{ $label }}">Own price (optional)</label>
                                <input id="new-price" name="price" inputmode="decimal" class="{{ $input }}">
                            </div>
                        @endcan
                    </div>
                    <div class="mt-sm md:w-48"><x-button>Add variant</x-button></div>
                </form>
            @endcan
        </section>

        {{-- Images (spec 06): the same manager as the images page --}}
        <div class="rounded border border-border bg-white p-lg">
            <x-admin.image-manager :product="$product" :images="$images" :max-images="$maxImages" />
        </div>

        @can('product.delete')
            <section class="rounded border border-border bg-white p-lg" aria-labelledby="delete-heading">
                <h2 id="delete-heading" class="text-lg font-semibold text-text-primary">Delete product</h2>
                <p class="mt-xs text-sm text-text-secondary">A product that customers have ordered cannot be deleted. Make it Inactive instead.</p>
                <form method="POST" action="{{ route('admin.catalogue.products.destroy', $product->id) }}" x-data="confirmFirst" x-on:submit="ask" data-confirm="Delete {{ $product->name }}? This cannot be undone." class="mt-sm">
                    @csrf @method('DELETE')
                    <button type="submit" class="inline-flex min-h-11 items-center rounded border border-error px-lg font-semibold text-error hover:bg-error hover:text-white">Delete product</button>
                </form>
            </section>
        @endcan
    </div>
@endsection
