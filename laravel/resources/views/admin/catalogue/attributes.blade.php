@extends('layouts.admin')

@section('title', 'Sizes and colours')

@section('content')
    <h1 class="text-2xl font-bold text-text-primary">Sizes, colours and other options</h1>
    <p class="mt-xs text-sm text-text-secondary">Create an option (for example Size or Colour) and its values (S, M, L / Black, Navy). Variants of a product are built from these values.</p>

    <form method="POST" action="{{ route('admin.catalogue.attributes.store') }}" x-data="submitOnce" x-on:submit="start" class="mt-lg grid gap-md rounded border border-border bg-white p-lg md:grid-cols-2">
        @csrf
        <h2 class="text-lg font-semibold text-text-primary md:col-span-2">Add an option</h2>
        <x-field name="name" label="Name" maxlength="150" hint="For example Size, Colour, Age group." />
        <div>
            <label for="type" class="block text-xs font-semibold text-text-primary">Kind <span class="text-error" aria-hidden="true">*</span></label>
            <select id="type" name="type" required class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                @foreach ($types as $type)
                    <option value="{{ $type->value }}" @selected(old('type') === $type->value)>{{ ucfirst(strtolower(str_replace('_', ' ', $type->value))) }}</option>
                @endforeach
            </select>
            @error('type')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
        </div>
        <div class="md:w-48"><x-button>Add option</x-button></div>
    </form>

    @if ($attributes->isEmpty())
        <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">No options yet. Add Size and Colour to start building variants.</p>
    @else
        <ul class="mt-2xl space-y-md">
            @foreach ($attributes as $attribute)
                <li class="rounded border border-border bg-white p-lg" data-testid="attribute-row">
                    <h2 class="font-semibold text-text-primary">{{ $attribute->name }} <span class="text-sm font-normal text-text-secondary">({{ ucfirst(strtolower(str_replace('_', ' ', $attribute->type->value))) }})</span></h2>

                    @if ($attribute->values->isEmpty())
                        <p class="mt-sm text-sm text-text-secondary">No values yet.</p>
                    @else
                        <ul class="mt-sm flex flex-wrap gap-sm">
                            @foreach ($attribute->values as $value)
                                <li class="inline-flex items-center gap-xs rounded border border-border px-md">
                                    <span class="py-sm text-sm text-text-primary">{{ $value->value }}</span>
                                    <form method="POST" action="{{ route('admin.catalogue.attributes.values.destroy', [$attribute->id, $value->id]) }}">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="inline-flex min-h-11 min-w-11 items-center justify-center text-error" aria-label="Remove {{ $value->value }}">&times;</button>
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    <form method="POST" action="{{ route('admin.catalogue.attributes.values.store', $attribute->id) }}" x-data="submitOnce" x-on:submit="start" class="mt-md flex flex-wrap items-end gap-sm">
                        @csrf
                        <div class="grow md:max-w-xs">
                            <label for="value-{{ $attribute->id }}" class="block text-xs font-semibold text-text-primary">Add a value</label>
                            <input id="value-{{ $attribute->id }}" name="value" maxlength="150" required class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                        </div>
                        <div class="w-32"><x-button>Add</x-button></div>
                    </form>
                </li>
            @endforeach
        </ul>

        <div class="mt-lg">{{ $attributes->links() }}</div>
    @endif
@endsection
