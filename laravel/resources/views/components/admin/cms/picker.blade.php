{{--
    An ordered product or category picker (spec 17). Search or choose, then reorder with Move up / Move down (48px) and press
    Save: ONE request carries the whole ordered list (13-homepage-cms §13.12). Products are searched through the CMS lookup
    route, so a Manager with only cms.manage can use it. The server checks every id.
--}}
@props(['kind', 'title', 'action', 'lookupUrl' => null, 'options' => [], 'selected' => [], 'note' => null])

@php
    $field = $kind === 'products' ? 'product_ids' : 'category_ids';
    $btn = 'inline-flex size-12 items-center justify-center rounded border border-border text-lg font-semibold text-text-primary hover:bg-surface';
@endphp

<section class="mt-2xl rounded border border-border bg-white p-lg" aria-labelledby="picker-{{ $kind }}"
         x-data="cmsPicker" data-lookup-url="{{ $lookupUrl }}" data-selected="{{ json_encode($selected) }}" data-options="{{ json_encode($options) }}">
    <h2 id="picker-{{ $kind }}" class="text-lg font-bold text-text-primary">{{ $title }}</h2>
    @if ($note)<p class="mt-xs text-sm text-text-secondary">{{ $note }}</p>@endif

    @if ($kind === 'products')
        <div class="mt-md flex flex-wrap items-end gap-sm">
            <div class="min-w-0 flex-1">
                <label for="picker-q-{{ $kind }}" class="block text-xs font-semibold text-text-primary">Search products</label>
                <input id="picker-q-{{ $kind }}" type="search" maxlength="100" x-model="q" x-on:keydown.enter.prevent="search" class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
            </div>
            <button type="button" x-on:click="search" x-bind:disabled="searching" class="inline-flex min-h-12 items-center rounded border border-text-primary px-lg font-semibold text-text-primary hover:bg-surface disabled:opacity-60">Search</button>
        </div>
        <p x-show="error" x-text="error" role="alert" class="mt-sm text-sm text-error" x-cloak></p>
        <ul class="mt-md flex flex-col gap-xs">
            <template x-for="r in results" x-bind:key="r.id">
                <li class="flex items-center justify-between gap-md rounded border border-border p-sm">
                    <span class="min-w-0 text-sm text-text-primary"><span x-text="r.name"></span> <span x-show="r.inactive" class="text-xs text-text-secondary" x-cloak>(inactive)</span></span>
                    <button type="button" x-bind:data-id="r.id" x-on:click="add" class="inline-flex min-h-12 shrink-0 items-center rounded border border-border px-lg text-sm font-semibold text-primary hover:bg-surface">Add</button>
                </li>
            </template>
        </ul>
    @else
        <div class="mt-md flex flex-wrap items-end gap-sm">
            <div class="min-w-0 flex-1">
                <label for="picker-select-{{ $kind }}" class="block text-xs font-semibold text-text-primary">Add a category</label>
                <select id="picker-select-{{ $kind }}" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                    <option value="">Choose a category</option>
                    <template x-for="o in available" x-bind:key="o.id"><option x-bind:value="o.id" x-text="o.name"></option></template>
                </select>
            </div>
            <button type="button" x-on:click="addFromSelect" class="inline-flex min-h-12 items-center rounded border border-text-primary px-lg font-semibold text-text-primary hover:bg-surface">Add</button>
        </div>
    @endif

    <form method="POST" action="{{ $action }}" x-on:submit="start" class="mt-lg">
        @csrf @method('PUT')
        <h3 class="text-sm font-semibold text-text-primary">Selected, in display order</h3>
        <p x-show="empty" class="mt-sm text-sm text-text-secondary" x-cloak>Nothing selected yet.</p>
        <ol class="mt-sm flex list-decimal flex-col gap-xs pl-2xl marker:font-semibold">
            <template x-for="(item, index) in selected" x-bind:key="item.id">
                <li class="flex flex-wrap items-center justify-between gap-sm rounded border border-border p-sm">
                    <span class="min-w-0 text-sm text-text-primary" x-text="item.name"></span>
                    <span class="flex gap-sm">
                        <button type="button" x-bind:data-index="index" x-on:click="up" aria-label="Move up" class="{{ $btn }}">↑</button>
                        <button type="button" x-bind:data-index="index" x-on:click="down" aria-label="Move down" class="{{ $btn }}">↓</button>
                        <button type="button" x-bind:data-index="index" x-on:click="remove" class="inline-flex min-h-12 items-center rounded border border-error px-lg text-sm font-semibold text-error hover:bg-surface">Remove</button>
                    </span>
                    <input type="hidden" name="{{ $field }}[]" x-bind:value="item.id">
                </li>
            </template>
        </ol>
        <p class="sr-only" role="status" aria-live="polite" x-text="announce"></p>
        <button type="submit" x-bind:disabled="busy" class="mt-md inline-flex min-h-12 items-center rounded bg-primary px-2xl font-semibold text-white hover:bg-primary-hover disabled:opacity-60">Save {{ strtolower($title) }}</button>
    </form>
</section>
