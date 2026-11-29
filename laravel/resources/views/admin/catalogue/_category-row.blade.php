{{-- One category: summary line plus an edit form and a delete form under <details>. --}}
@php($active = $category->status->value === 'ACTIVE')
<div class="flex flex-wrap items-center justify-between gap-sm">
    <div>
        <span class="font-semibold text-text-primary">{{ $category->name }}</span>
        <span class="ml-sm text-xs font-semibold {{ $active ? 'text-accent' : 'text-error' }}">{{ $active ? 'Active' : 'Inactive' }}</span>
        <p class="text-sm text-text-secondary">
            {{ $category->products_count }} {{ \Illuminate\Support\Str::plural('product', $category->products_count) }}
            @unless ($isChild) · {{ $category->children_count }} {{ \Illuminate\Support\Str::plural('subcategory', $category->children_count) }} @endunless
            · /{{ $category->slug }}
        </p>
    </div>
</div>

<details class="mt-sm">
    <summary class="inline-flex min-h-11 cursor-pointer items-center font-semibold text-primary">Edit</summary>
    <div class="mt-sm space-y-md">
        <form method="POST" action="{{ route('admin.catalogue.categories.update', $category->id) }}" x-data="submitOnce" x-on:submit="start" class="grid gap-md md:grid-cols-2">
            @csrf @method('PATCH')
            <div>
                <label for="name-{{ $category->id }}" class="block text-xs font-semibold text-text-primary">Name</label>
                <input id="name-{{ $category->id }}" name="name" value="{{ $category->name }}" maxlength="150" required class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
            </div>
            <div>
                <label for="status-{{ $category->id }}" class="block text-xs font-semibold text-text-primary">Visibility</label>
                <select id="status-{{ $category->id }}" name="status" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                    <option value="ACTIVE" @selected($active)>Active</option>
                    <option value="INACTIVE" @selected(! $active)>Inactive</option>
                </select>
            </div>
            <div>
                <label for="order-{{ $category->id }}" class="block text-xs font-semibold text-text-primary">Display order (lowest first)</label>
                <input id="order-{{ $category->id }}" name="display_order" type="number" min="0" max="100000" value="{{ $category->display_order }}" class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
            </div>
            <div>
                <label for="parent-{{ $category->id }}" class="block text-xs font-semibold text-text-primary">Parent category</label>
                <select id="parent-{{ $category->id }}" name="parent_id" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                    <option value="">None (top level)</option>
                    @foreach ($parents as $parent)
                        @continue($parent->id === $category->id)
                        <option value="{{ $parent->id }}" @selected($category->parent_id === $parent->id)>{{ $parent->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="md:col-span-2">
                <label for="desc-{{ $category->id }}" class="block text-xs font-semibold text-text-primary">Description</label>
                <textarea id="desc-{{ $category->id }}" name="description" rows="2" maxlength="5000" class="mt-xs block w-full rounded border border-border px-md py-sm text-base focus:border-2 focus:border-primary focus:outline-none">{{ $category->description }}</textarea>
            </div>
            <div class="md:w-48"><x-button>Save</x-button></div>
        </form>

        <form method="POST" action="{{ route('admin.catalogue.categories.destroy', $category->id) }}" x-data="confirmFirst" x-on:submit="ask"
              data-confirm="Delete {{ $category->name }}? This cannot be undone.">
            @csrf @method('DELETE')
            <button type="submit" class="inline-flex min-h-11 items-center rounded border border-error px-lg font-semibold text-error hover:bg-error hover:text-white">Delete category</button>
        </form>
    </div>
</details>
