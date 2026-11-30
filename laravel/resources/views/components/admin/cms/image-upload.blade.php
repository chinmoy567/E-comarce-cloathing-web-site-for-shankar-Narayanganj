{{--
    One CMS image (spec 17, 13-homepage-cms §13.11). The file goes through the storage pipeline (content check, re-encode),
    and the returned address is kept in a hidden field that the section or campaign form saves. Alpine only fills the field.
--}}
@props(['name', 'label', 'kind', 'url' => null])

<div x-data="cmsImage" data-url="{{ $url }}" data-kind="{{ $kind }}" data-upload-url="{{ route('admin.homepage.images.store') }}">
    <p class="block text-xs font-semibold text-text-primary" id="{{ $name }}-label">{{ $label }}</p>
    <input type="hidden" name="{{ $name }}" x-bind:value="url" value="{{ $url }}">
    <div class="mt-xs rounded border border-border bg-surface p-sm">
        <img x-show="hasImage" x-bind:src="url" alt="" width="320" height="120" class="h-auto max-h-32 w-auto max-w-full rounded" x-cloak>
        <p x-show="noImage" class="text-sm text-text-secondary">No image yet.</p>
    </div>
    <div class="mt-sm flex flex-wrap items-center gap-sm">
        <label class="inline-flex min-h-12 cursor-pointer items-center rounded border border-text-primary px-lg text-sm font-semibold text-text-primary hover:bg-surface">
            <span x-show="idle">Choose image</span><span x-show="busy" x-cloak>Uploading…</span>
            <input type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" aria-labelledby="{{ $name }}-label" x-on:change="pick" x-bind:disabled="busy">
        </label>
        <button type="button" x-show="hasImage" x-on:click="clear" class="inline-flex min-h-12 items-center rounded border border-error px-lg text-sm font-semibold text-error hover:bg-surface" x-cloak>Remove</button>
    </div>
    <p x-show="error" x-text="error" role="alert" class="mt-xs text-sm text-error" x-cloak></p>
    @php($ek = str_replace(['[', ']'], ['.', ''], $name))
    @error($ek)<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
</div>
