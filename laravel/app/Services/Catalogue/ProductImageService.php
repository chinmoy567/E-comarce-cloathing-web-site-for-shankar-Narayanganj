<?php

namespace App\Services\Catalogue;

use App\Enums\ActorType;
use App\Exceptions\Conflict;
use App\Exceptions\NotFound;
use App\Exceptions\ValidationFailed;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Storage\StorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Product images (spec 06, 05-admin §5.1). Every change to one product's images runs in a
 * transaction that first locks the product row, so the image limit, the one-primary rule and
 * the ordering cannot be broken by two requests at once. Each change writes an audit row in
 * the same transaction (§5.15 rule 10).
 *
 * product_images stays the source of truth for order and primary; storage_objects is the
 * registry of the physical files.
 */
final class ProductImageService
{
    public function __construct(
        private readonly StorageService $storage,
        private readonly AuditLogger $audit,
    ) {}

    /** @return Collection<int, ProductImage> in display order, with their registry rows */
    public function list(string $productId): Collection
    {
        $this->product($productId);

        return ProductImage::query()
            ->with('storageObject')
            ->where('product_id', $productId)
            ->orderBy('display_order')->orderBy('created_at')->orderBy('id')
            ->get();
    }

    public function upload(string $productId, UploadedFile $file, ?string $altText, User $actor): ProductImage
    {
        $this->product($productId);
        $this->assertRoom($productId); // cheap early refusal before any image work

        $stored = $this->storage->writeImage($file, 'public', 'product', $productId);

        try {
            return DB::transaction(function () use ($productId, $stored, $altText, $actor) {
                $this->lock($productId);
                $this->assertRoom($productId);

                $object = $this->storage->register($stored, $actor->id);
                $existing = ProductImage::query()->where('product_id', $productId);

                $image = ProductImage::query()->create([
                    'product_id' => $productId,
                    'storage_path' => $object->object_path,
                    'storage_object_id' => $object->id,
                    'alt_text' => $this->cleanAlt($altText),
                    'display_order' => $existing->exists() ? ((int) $existing->max('display_order')) + 1 : 0,
                    'is_primary' => ! $existing->exists(),
                ]);

                $this->record($actor, $productId, 'product_image_uploaded', null, ['image_id' => $image->id, 'is_primary' => $image->is_primary]);

                return $image->load('storageObject');
            });
        } catch (Throwable $e) {
            $this->storage->discard($stored); // a failed insert leaves no file behind
            throw $e;
        }
    }

    /**
     * Apply a full ordered list in one transaction. The list must be exactly the product's images.
     *
     * @param  list<string>  $orderedIds
     * @return Collection<int, ProductImage>
     */
    public function reorder(string $productId, array $orderedIds, User $actor): Collection
    {
        $this->product($productId);

        DB::transaction(function () use ($productId, $orderedIds, $actor) {
            $this->lock($productId);
            $current = ProductImage::query()->where('product_id', $productId)->orderBy('display_order')->orderBy('id')->pluck('id')->all();

            $sameSet = count($orderedIds) === count($current)
                && count(array_unique($orderedIds)) === count($orderedIds)
                && array_diff($orderedIds, $current) === [];
            if (! $sameSet) {
                throw new ValidationFailed('The list must contain every image of this product exactly once.', [
                    ['field' => 'image_ids', 'message' => 'The list must contain every image of this product exactly once.'],
                ]);
            }

            foreach ($orderedIds as $position => $id) {
                ProductImage::query()->whereKey($id)->update(['display_order' => $position]);
            }

            $this->record($actor, $productId, 'product_images_reordered', ['image_ids' => $current], ['image_ids' => $orderedIds]);
        });

        return $this->list($productId);
    }

    public function setPrimary(string $imageId, User $actor): ProductImage
    {
        $productId = $this->image($imageId)->product_id;

        return DB::transaction(function () use ($productId, $imageId, $actor) {
            $this->lock($productId);
            $image = ProductImage::query()->where('product_id', $productId)->whereKey($imageId)->lockForUpdate()->first()
                ?? throw new NotFound('Image not found.');

            $previous = ProductImage::query()->where('product_id', $productId)->where('is_primary', true)->value('id');
            if ($previous !== $image->id) {
                // Clear first, then set: the unique key on the generated column forbids two at once.
                ProductImage::query()->where('product_id', $productId)->where('is_primary', true)->update(['is_primary' => false]);
                $image->forceFill(['is_primary' => true])->save();
                $this->record($actor, $productId, 'product_image_primary_set', ['image_id' => $previous], ['image_id' => $image->id]);
            }

            return $image->load('storageObject');
        });
    }

    public function updateAltText(string $imageId, ?string $altText, User $actor): ProductImage
    {
        $image = $this->image($imageId);

        return DB::transaction(function () use ($image, $altText, $actor) {
            $this->lock($image->product_id);
            $image = ProductImage::query()->whereKey($image->id)->lockForUpdate()->first() ?? throw new NotFound('Image not found.');

            $previous = $image->alt_text;
            $image->forceFill(['alt_text' => $this->cleanAlt($altText)])->save();
            $this->record($actor, $image->product_id, 'product_image_alt_updated', ['image_id' => $image->id, 'alt_text' => $previous], ['image_id' => $image->id, 'alt_text' => $image->alt_text]);

            return $image->load('storageObject');
        });
    }

    /**
     * Delete the row, promote a successor if it was primary, then remove the file as the last step:
     * if the disk refuses, the whole change rolls back and the image stays.
     */
    public function delete(string $imageId, User $actor): void
    {
        $productId = $this->image($imageId)->product_id;

        DB::transaction(function () use ($productId, $imageId, $actor) {
            $this->lock($productId);
            $image = ProductImage::query()->with('storageObject')->where('product_id', $productId)->whereKey($imageId)->lockForUpdate()->first()
                ?? throw new NotFound('Image not found.');

            $wasPrimary = $image->is_primary;
            $image->delete();

            $promoted = null;
            if ($wasPrimary) {
                $next = ProductImage::query()->where('product_id', $productId)->orderBy('display_order')->orderBy('created_at')->orderBy('id')->first();
                if ($next !== null) {
                    $next->forceFill(['is_primary' => true])->save();
                    $promoted = $next->id;
                }
            }

            $this->record($actor, $productId, 'product_image_deleted', ['image_id' => $imageId, 'was_primary' => $wasPrimary], ['promoted_image_id' => $promoted]);

            if ($image->storageObject !== null) {
                $this->storage->delete($image->storageObject);
            }
        });
    }

    /** Presentation data shared by the page and the JSON responses. */
    public function present(ProductImage $image): array
    {
        $object = $image->storageObject;

        return [
            'id' => $image->id,
            'url' => $image->url(),
            'srcset' => $object !== null && $object->deleted_at === null ? $this->storage->srcset($object) : null,
            'altText' => $image->alt_text,
            'displayOrder' => (int) $image->display_order,
            'isPrimary' => (bool) $image->is_primary,
            'width' => $object?->width,
            'height' => $object?->height,
        ];
    }

    private function product(string $id): Product
    {
        return Product::query()->find($id) ?? throw new NotFound('Product not found.');
    }

    private function image(string $id): ProductImage
    {
        return ProductImage::query()->find($id) ?? throw new NotFound('Image not found.');
    }

    /** Serialises every image change for one product. */
    private function lock(string $productId): void
    {
        Product::query()->whereKey($productId)->lockForUpdate()->first() ?? throw new NotFound('Product not found.');
    }

    private function assertRoom(string $productId): void
    {
        $max = (int) config('frabrilike.storage.max_images_per_product');
        if (ProductImage::query()->where('product_id', $productId)->count() >= $max) {
            throw Conflict::withCode('IMAGE_LIMIT_REACHED', "A product can have at most {$max} images.");
        }
    }

    private function cleanAlt(?string $alt): ?string
    {
        $alt = $alt === null ? null : trim($alt);

        return $alt === '' ? null : $alt;
    }

    private function record(User $actor, string $productId, string $action, ?array $previous, ?array $new): void
    {
        $this->audit->append([
            'entity_type' => 'product',
            'entity_id' => $productId,
            'action' => $action,
            'previous_value' => $previous,
            'new_value' => $new,
            'actor_user_id' => $actor->id,
            'actor_type' => ActorType::USER,
        ]);
    }
}
