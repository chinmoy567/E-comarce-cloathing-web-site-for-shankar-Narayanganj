@extends('layouts.admin')

@section('title', 'Add product')

@section('content')
    <a href="{{ route('admin.catalogue.products.index') }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-primary hover:underline">&larr; Products</a>
    <h1 class="text-2xl font-bold text-text-primary">Add product</h1>
    <p class="mt-xs text-sm text-text-secondary">The product is saved as Inactive (hidden from customers). You add pictures and make it Active on the next page.</p>

    @if ($categories->isEmpty())
        <p class="mt-lg rounded border border-border bg-white p-lg text-text-secondary">Create a category first, then come back to add a product.
            @can('category.manage') <a href="{{ route('admin.catalogue.categories.index') }}" class="font-semibold text-primary hover:underline">Go to Categories</a> @endcan
        </p>
    @else
        @php($rows = old('variants', [[]]))
        <form method="POST" action="{{ route('admin.catalogue.products.store') }}" x-data="submitOnce" x-on:submit="start" class="mt-lg space-y-lg">
            @csrf
            <section class="grid gap-md rounded border border-border bg-white p-lg md:grid-cols-2" aria-labelledby="details-heading">
                <h2 id="details-heading" class="text-lg font-semibold text-text-primary md:col-span-2">Details</h2>
                <div class="md:col-span-2"><x-field name="name" label="Name" maxlength="200" /></div>
                <div>
                    <label for="category_id" class="block text-xs font-semibold text-text-primary">Category <span class="text-error" aria-hidden="true">*</span></label>
                    <select id="category_id" name="category_id" required class="mt-xs block min-h-11 w-full rounded border @error('category_id') border-2 border-error @else border-border @enderror bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                        <option value="">Choose…</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" @selected(old('category_id') === $category->id)>{{ $category->parent_id ? '— ' : '' }}{{ $category->name }}{{ $category->status->value === 'ACTIVE' ? '' : ' (inactive)' }}</option>
                        @endforeach
                    </select>
                    @error('category_id')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                    <label class="mt-xs flex min-h-11 items-center gap-sm text-sm text-text-secondary">
                        <input type="checkbox" name="acknowledge_inactive_category" value="1" @checked(old('acknowledge_inactive_category'))> Allow an inactive category
                    </label>
                </div>
                <x-field name="sku" label="SKU (optional)" :required="false" maxlength="64" />
                <x-field name="base_price" label="Price (৳)" inputmode="decimal" maxlength="13" />
                <x-field name="compare_at_price" label="Compare-at price (৳, optional)" inputmode="decimal" :required="false" maxlength="13" hint="The old price shown crossed out. It must not be lower than the price." />
                <x-field name="weight_grams" label="Weight in grams (optional)" inputmode="numeric" :required="false" maxlength="7" />
                <label class="flex min-h-11 items-center gap-sm self-end text-sm text-text-primary">
                    <input type="hidden" name="is_featured" value="0"><input type="checkbox" name="is_featured" value="1" @checked(old('is_featured'))> Featured
                </label>
                <div class="md:col-span-2">
                    <label for="description" class="block text-xs font-semibold text-text-primary">Description (optional)</label>
                    <textarea id="description" name="description" rows="5" maxlength="20000" class="mt-xs block min-h-[120px] w-full rounded border @error('description') border-2 border-error @else border-border @enderror px-md py-sm text-base focus:border-2 focus:border-primary focus:outline-none">{{ old('description') }}</textarea>
                    @error('description')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
                </div>
            </section>

            <section class="rounded border border-border bg-white p-lg" aria-labelledby="variants-heading" x-data="variantRows">
                <h2 id="variants-heading" class="text-lg font-semibold text-text-primary">Variants</h2>
                <p class="mt-xs text-sm text-text-secondary">Stock is kept per variant. A product with no options has one variant with every option set to None.
                    @can('product.attribute.manage') <a href="{{ route('admin.catalogue.attributes.index') }}" class="font-semibold text-primary hover:underline">Manage sizes &amp; colours</a> @endcan
                </p>
                @error('variants')<p class="mt-sm text-sm text-error">{{ $message }}</p>@enderror
                @foreach ($errors->get('variants.*') as $messages)<p class="mt-sm text-sm text-error">{{ $messages[0] }}</p>@endforeach

                <div x-ref="rows" class="mt-md space-y-md">
                    @foreach ($rows as $i => $row)
                        <x-admin.catalogue.variant-row :i="$i" :options="$attributeOptions" :row="$row" />
                    @endforeach
                </div>
                <template x-ref="template"><x-admin.catalogue.variant-row i="__INDEX__" :options="$attributeOptions" /></template>
                <button type="button" x-on:click="add" class="mt-md inline-flex min-h-11 items-center rounded border border-primary px-lg font-semibold text-primary hover:bg-primary hover:text-white">Add another variant</button>
            </section>

            <div class="md:w-64"><x-button>Create product</x-button></div>
        </form>
    @endif
@endsection
