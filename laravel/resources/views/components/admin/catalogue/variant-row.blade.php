{{--
    One variant row of the new-product form. $i is the row number (or the literal __INDEX__ in the
    <template>). $row holds old input. Price fields show only to users who may set prices.
--}}
@props(['i', 'options', 'row' => []])
<div data-variant-row class="rounded border border-border p-md">
    <div class="grid gap-sm md:grid-cols-3">
        @foreach ($options as $attribute)
            <div>
                <label for="v{{ $i }}-attr-{{ $attribute->id }}" class="block text-xs font-semibold text-text-primary">{{ $attribute->name }}</label>
                <select id="v{{ $i }}-attr-{{ $attribute->id }}" name="variants[{{ $i }}][attribute_value_ids][]" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                    <option value="">None</option>
                    @foreach ($attribute->values as $value)
                        <option value="{{ $value->id }}" @selected(in_array($value->id, $row['attribute_value_ids'] ?? [], true))>{{ $value->value }}</option>
                    @endforeach
                </select>
            </div>
        @endforeach
        <div>
            <label for="v{{ $i }}-stock" class="block text-xs font-semibold text-text-primary">Stock <span class="text-error" aria-hidden="true">*</span></label>
            <input id="v{{ $i }}-stock" name="variants[{{ $i }}][stock_quantity]" type="number" min="0" max="1000000" inputmode="numeric" required value="{{ $row['stock_quantity'] ?? 0 }}" class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
        </div>
        <div>
            <label for="v{{ $i }}-sku" class="block text-xs font-semibold text-text-primary">SKU (optional)</label>
            <input id="v{{ $i }}-sku" name="variants[{{ $i }}][sku]" maxlength="64" value="{{ $row['sku'] ?? '' }}" class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
        </div>
        <div>
            <label for="v{{ $i }}-low" class="block text-xs font-semibold text-text-primary">Low-stock warning at</label>
            <input id="v{{ $i }}-low" name="variants[{{ $i }}][low_stock_threshold]" type="number" min="0" max="1000000" inputmode="numeric" value="{{ $row['low_stock_threshold'] ?? 5 }}" class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
        </div>
        @can('product.price.manage')
            <div>
                <label for="v{{ $i }}-price" class="block text-xs font-semibold text-text-primary">Own price (optional)</label>
                <input id="v{{ $i }}-price" name="variants[{{ $i }}][price]" inputmode="decimal" value="{{ $row['price'] ?? '' }}" class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
            </div>
        @endcan
    </div>
    <button type="button" x-on:click="remove" class="mt-sm inline-flex min-h-11 items-center font-semibold text-error">Remove this variant</button>
</div>
