{{--
    Product image manager (spec 06). Used on the product images page and, in Step 9, inside the product editor.
    $product: the Product. $images: ProductImageService::present() arrays in display order. $maxImages: the limit.

    Everything works with plain forms (upload, move, main image, description, delete); Alpine only adds the
    preview, the quick file check and the progress bar. The server re-checks everything, so the browser check is
    feedback only (frontend skill §2).
--}}
@props(['product', 'images', 'maxImages' => 10])

@php
    $ids = collect($images)->pluck('id')->all();
    // The whole ordered list with two neighbours swapped (the reorder route takes the full list).
    $swap = function (array $list, int $a, int $b): array {
        [$list[$a], $list[$b]] = [$list[$b], $list[$a]];

        return $list;
    };
@endphp
@php($full = count($images) >= $maxImages)

<section aria-labelledby="images-heading">
    <h2 id="images-heading" class="text-lg font-semibold text-text-primary">Images</h2>
    <p class="mt-xs text-sm text-text-secondary">{{ count($images) }} of {{ $maxImages }}. The first image is the main one. JPG, PNG or WebP, up to 5 MB. Add a short description of what the picture shows.</p>

    @can('product.image.manage')
        @if ($full)
            <p class="mt-md rounded border border-border bg-white p-md text-sm text-text-secondary">This product has the most images allowed. Delete one to add another.</p>
        @else
            <form method="POST" action="{{ route('admin.catalogue.products.images.store', $product->id) }}" enctype="multipart/form-data"
                  x-data="imageUploader" x-on:submit="send" class="mt-md rounded border border-border bg-white p-lg" data-testid="image-upload-form">
                @csrf
                <label for="image-file" class="flex min-h-[60px] w-full cursor-pointer items-center justify-center rounded border border-dashed border-primary px-lg text-center font-semibold text-primary hover:bg-surface">
                    Tap to upload or take photo
                </label>
                <input id="image-file" name="file" type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" x-on:change="choose" required>

                <template x-if="preview">
                    <img x-bind:src="preview" alt="Preview of the selected image" class="mt-md h-32 w-32 rounded border border-border object-cover">
                </template>

                <label for="image-alt" class="mt-md block text-sm font-medium text-text-primary">Description (alt text) <span class="text-text-secondary">- say what the picture shows</span></label>
                <input id="image-alt" name="alt_text" type="text" maxlength="255" value="{{ old('alt_text') }}" autocomplete="off"
                       class="mt-xs block min-h-11 w-full rounded border border-border px-md focus:border-primary">

                <p role="alert" class="mt-sm text-sm text-error" x-show="error" x-text="error"></p>
                @error('file')<p role="alert" class="mt-sm text-sm text-error" x-show="!error">{{ $message }}</p>@enderror
                @error('alt_text')<p role="alert" class="mt-sm text-sm text-error">{{ $message }}</p>@enderror

                <progress max="100" x-bind:value="progress" x-show="uploading" class="mt-md w-full" aria-label="Upload progress"></progress>

                <button type="submit" x-bind:disabled="uploading" class="mt-md inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active disabled:opacity-60">
                    <span x-show="!uploading">Upload image</span><span x-show="uploading" x-cloak>Uploading...</span>
                </button>
            </form>
        @endif
    @endcan

    @if (count($images) === 0)
        <p class="mt-lg rounded border border-border bg-white p-lg text-text-secondary">No images yet.</p>
    @else
        <ul class="mt-lg grid gap-lg sm:grid-cols-2 lg:grid-cols-3" data-testid="image-list">
            @foreach ($images as $i => $image)
                <li class="rounded border border-border bg-white p-md" data-image-id="{{ $image['id'] }}">
                    <x-product-image :image="$image" sizes="(min-width: 1024px) 25vw, 50vw" :eager="$i === 0" />
                    <p class="mt-sm text-sm font-medium text-text-primary">
                        @if ($image['isPrimary']) <span class="rounded border border-accent px-sm py-xs text-accent">Main image</span> @else Image {{ $i + 1 }} @endif
                    </p>

                    @can('product.image.manage')
                        <form method="POST" action="{{ route('admin.catalogue.images.update', $image['id']) }}" class="mt-sm">
                            @csrf
                            @method('PATCH')
                            <label for="alt-{{ $image['id'] }}" class="block text-sm font-medium text-text-primary">Description</label>
                            <input id="alt-{{ $image['id'] }}" name="alt_text" type="text" maxlength="255" value="{{ $image['altText'] }}" placeholder="What does this picture show?"
                                   class="mt-xs block min-h-11 w-full rounded border border-border px-md focus:border-primary">
                            <button type="submit" class="mt-xs inline-flex min-h-11 items-center rounded border border-border px-lg text-sm font-semibold text-text-primary hover:border-primary">Save description</button>
                        </form>

                        <div class="mt-sm flex flex-wrap gap-sm">
                            @if ($i > 0)
                                                                <form method="POST" action="{{ route('admin.catalogue.products.images.reorder', $product->id) }}">
                                    @csrf @method('PATCH')
                                    @foreach ($swap($ids, $i - 1, $i) as $id)<input type="hidden" name="image_ids[]" value="{{ $id }}">@endforeach
                                    <button type="submit" aria-label="Move image {{ $i + 1 }} up" class="inline-flex size-11 items-center justify-center rounded border border-border text-text-primary hover:border-primary">&uarr;</button>
                                </form>
                            @endif
                            @if ($i < count($images) - 1)
                                                                <form method="POST" action="{{ route('admin.catalogue.products.images.reorder', $product->id) }}">
                                    @csrf @method('PATCH')
                                    @foreach ($swap($ids, $i, $i + 1) as $id)<input type="hidden" name="image_ids[]" value="{{ $id }}">@endforeach
                                    <button type="submit" aria-label="Move image {{ $i + 1 }} down" class="inline-flex size-11 items-center justify-center rounded border border-border text-text-primary hover:border-primary">&darr;</button>
                                </form>
                            @endif
                            @unless ($image['isPrimary'])
                                <form method="POST" action="{{ route('admin.catalogue.images.primary', $image['id']) }}">
                                    @csrf
                                    <button type="submit" class="inline-flex min-h-11 items-center rounded border border-border px-lg text-sm font-semibold text-text-primary hover:border-primary">Set as main</button>
                                </form>
                            @endunless
                            <form method="POST" action="{{ route('admin.catalogue.images.destroy', $image['id']) }}" x-data="confirmFirst" data-confirm="Delete this image? This cannot be undone." x-on:submit="ask">
                                @csrf @method('DELETE')
                                <button type="submit" class="inline-flex min-h-11 items-center rounded border border-error px-lg text-sm font-semibold text-error hover:bg-error hover:text-white">Delete</button>
                            </form>
                        </div>
                    @endcan
                </li>
            @endforeach
        </ul>
    @endif
</section>
