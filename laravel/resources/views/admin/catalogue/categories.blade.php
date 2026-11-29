@extends('layouts.admin')

@section('title', 'Categories')

@section('content')
    <h1 class="text-2xl font-bold text-text-primary">Categories</h1>
    <p class="mt-xs text-sm text-text-secondary">Categories group products. A category can have subcategories (two levels). Make a category Inactive to hide it; delete only when it is empty.</p>

    {{-- Add --}}
    <form method="POST" action="{{ route('admin.catalogue.categories.store') }}" x-data="submitOnce" x-on:submit="start" class="mt-lg grid gap-md rounded border border-border bg-white p-lg md:grid-cols-2">
        @csrf
        <h2 class="text-lg font-semibold text-text-primary md:col-span-2">Add a category</h2>
        <x-field name="name" label="Name" maxlength="150" />
        <div>
            <label for="parent_id" class="block text-xs font-semibold text-text-primary">Parent category</label>
            <select id="parent_id" name="parent_id" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                <option value="">None (top level)</option>
                @foreach ($parents as $parent)
                    <option value="{{ $parent->id }}" @selected(old('parent_id') === $parent->id)>{{ $parent->name }}</option>
                @endforeach
            </select>
            @error('parent_id')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
        </div>
        <div class="md:col-span-2">
            <label for="description" class="block text-xs font-semibold text-text-primary">Description (optional)</label>
            <textarea id="description" name="description" rows="2" maxlength="5000" class="mt-xs block w-full rounded border border-border px-md py-sm text-base focus:border-2 focus:border-primary focus:outline-none">{{ old('description') }}</textarea>
            @error('description')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
        </div>
        <div class="md:col-span-2 md:w-48"><x-button>Add category</x-button></div>
    </form>

    @if ($categories->isEmpty())
        <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">No categories yet. Add the first one above.</p>
    @else
        <ul class="mt-2xl space-y-md">
            @foreach ($categories as $category)
                <li class="rounded border border-border bg-white p-lg" data-testid="category-row">
                    @include('admin.catalogue._category-row', ['category' => $category, 'parents' => $parents, 'isChild' => false])
                    @if ($category->children->isNotEmpty())
                        <ul class="mt-md space-y-sm border-l-2 border-border pl-lg">
                            @foreach ($category->children as $child)
                                <li data-testid="subcategory-row">@include('admin.catalogue._category-row', ['category' => $child, 'parents' => $parents, 'isChild' => true])</li>
                            @endforeach
                        </ul>
                    @endif
                </li>
            @endforeach
        </ul>

        <div class="mt-lg">{{ $categories->links() }}</div>
    @endif
@endsection
