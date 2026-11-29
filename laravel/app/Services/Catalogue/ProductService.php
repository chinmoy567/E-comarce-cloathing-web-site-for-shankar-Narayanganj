<?php

namespace App\Services\Catalogue;

use App\Enums\ActorType;
use App\Enums\ProductStatus;
use App\Exceptions\Conflict;
use App\Exceptions\NotFound;
use App\Exceptions\ValidationFailed;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\HtmlSanitizer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Products, their variants, price, visibility and stock (spec 05, 05-admin-operations §5.1).
 *
 * Rules kept here (the controllers only authorize and redirect):
 *  - stock lives on variants only; "out of stock" is derived (Product::isOutOfStock()), never stored;
 *  - a new product starts INACTIVE; status and is_featured are independent;
 *  - the slug is generated, never accepted from the client, and never changes on rename;
 *  - price, visibility and stock each have their own method, so each can be gated and audited alone;
 *  - a product or variant that an order refers to is never deleted (§8.23 principle);
 *  - descriptions are sanitized before storage (§11.6).
 */
final class ProductService
{
    public function __construct(
        private readonly SlugService $slugs,
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{q?: ?string, category_id?: ?string, status?: ?string, stock?: ?string}  $filters
     */
    public function paginate(array $filters, int $pageSize, int $page): LengthAwarePaginator
    {
        $query = Product::query()
            ->with(['category:id,name', 'images' => fn ($q) => $q->where('is_primary', true)])
            ->withSum(['variants as active_stock' => fn ($q) => $q->where('is_active', true)], 'stock_quantity')
            ->withCount('variants');

        if (($q = trim((string) ($filters['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes($q, '\\%_').'%';
            $query->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('slug', 'like', $like));
        }
        if (! empty($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (($filters['stock'] ?? null) === 'out') {
            $query->whereRaw('COALESCE((SELECT SUM(v.stock_quantity) FROM product_variants v WHERE v.product_id = products.id AND v.is_active = 1), 0) = 0');
        }

        return $query->orderByDesc('created_at')->orderBy('id')->paginate($pageSize, ['*'], 'page', $page);
    }

    public function find(string $id): Product
    {
        return Product::query()
            ->with([
                'category', 'images' => fn ($q) => $q->orderBy('display_order'),
                'variants' => fn ($q) => $q->orderBy('created_at')->orderBy('id'),
                'variants.attributeValues.attribute',
            ])
            ->find($id) ?? throw new NotFound('Product not found.');
    }

    /**
     * Create a product with its variants in one transaction. Every product has at least one variant:
     * a product with no options passes one variant with an empty attribute_value_ids.
     *
     * @param  array<string, mixed>  $data  validated StoreProductRequest data
     */
    public function create(User $actor, array $data): Product
    {
        $variants = $data['variants'];
        $this->assertCategoryUsable($data['category_id'], (bool) ($data['acknowledge_inactive_category'] ?? false));
        $this->assertDistinctCombinations(array_map(fn ($v) => $v['attribute_value_ids'] ?? [], $variants));
        $description = $this->cleanDescription($data['description'] ?? null);

        return $this->slugs->withUniqueSlug($data['name'], 'products_slug_key', fn (string $slug) => $this->guardSku(fn () => DB::transaction(function () use ($actor, $data, $variants, $slug, $description) {
            $product = Product::query()->create([
                'category_id' => $data['category_id'],
                'name' => $data['name'],
                'slug' => $slug,
                'sku' => $this->blank($data['sku'] ?? null),
                'description' => $description,
                'base_price' => $data['base_price'],
                'compare_at_price' => $data['compare_at_price'] ?? null,
                'status' => ProductStatus::INACTIVE, // new products start hidden
                'is_featured' => (bool) ($data['is_featured'] ?? false),
                'weight_grams' => $data['weight_grams'] ?? null,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            foreach ($variants as $variant) {
                $this->insertVariant($product->id, $variant);
            }

            $this->record($actor, 'product', $product->id, 'product_created', null, ['name' => $product->name, 'slug' => $product->slug]);

            return $product;
        })));
    }

    /**
     * Name, SKU, description, category, weight and the featured flag. Not price, status or stock:
     * those have their own methods and permissions. The slug is not touched.
     *
     * @param  array<string, mixed>  $changes
     */
    public function update(User $actor, string $id, array $changes): Product
    {
        if (array_key_exists('category_id', $changes)) {
            $this->assertCategoryUsable($changes['category_id'], (bool) ($changes['acknowledge_inactive_category'] ?? false));
        }
        unset($changes['acknowledge_inactive_category']);
        if (array_key_exists('description', $changes)) {
            $changes['description'] = $this->cleanDescription($changes['description']);
        }
        if (array_key_exists('sku', $changes)) {
            $changes['sku'] = $this->blank($changes['sku']);
        }

        return $this->guardSku(fn () => DB::transaction(function () use ($actor, $id, $changes) {
            $product = Product::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Product not found.');

            $before = $product->only(array_keys($changes));
            $product->forceFill($changes + ['updated_by' => $actor->id])->save();
            $after = $product->only(array_keys($changes));

            if ($before !== $after) {
                $this->record($actor, 'product', $id, 'product_updated', $this->plain($before), $this->plain($after));
            }

            return $product;
        }));
    }

    /** @param array{base_price?: string, compare_at_price?: ?string} $changes */
    public function updatePrice(User $actor, string $id, array $changes): Product
    {
        return DB::transaction(function () use ($actor, $id, $changes) {
            $product = Product::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Product not found.');

            $before = ['base_price' => $product->base_price, 'compare_at_price' => $product->compare_at_price];
            $product->forceFill($changes + ['updated_by' => $actor->id]);
            // The CHECK would refuse this too; saying so here gives the admin a field message, not a 500.
            if ($product->compare_at_price !== null && bccomp((string) $product->compare_at_price, (string) $product->base_price, 2) < 0) {
                throw $this->invalid('compare_at_price', 'The compare-at price cannot be lower than the price.');
            }
            $product->save();

            $this->record($actor, 'product', $id, 'price_updated', $before, ['base_price' => $product->base_price, 'compare_at_price' => $product->compare_at_price]);

            return $product;
        });
    }

    public function updateVisibility(User $actor, string $id, ProductStatus $status): Product
    {
        return DB::transaction(function () use ($actor, $id, $status) {
            $product = Product::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Product not found.');

            $previous = $product->status;
            if ($previous !== $status) {
                $product->forceFill(['status' => $status, 'updated_by' => $actor->id])->save();
                $this->record($actor, 'product', $id, 'visibility_updated', ['status' => $previous->value], ['status' => $status->value]);
            }

            return $product;
        });
    }

    /** 409 PRODUCT_REFERENCED once any order line refers to it: deactivate instead. */
    public function delete(User $actor, string $id): void
    {
        DB::transaction(function () use ($actor, $id) {
            $product = Product::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Product not found.');

            if (DB::table('order_items')->where('product_id', $id)->exists()) {
                throw Conflict::withCode('PRODUCT_REFERENCED', 'This product has been ordered and cannot be deleted. Make it inactive instead.');
            }

            // Carts hold no price and no stock claim, so lines for a deleted product are simply dropped.
            DB::table('cart_items')->whereIn('product_variant_id', ProductVariant::query()->where('product_id', $id)->select('id'))->delete();

            $product->delete(); // variants, images and their files go with it
            $this->record($actor, 'product', $id, 'product_deleted', ['name' => $product->name, 'slug' => $product->slug], null);
        });
    }

    // ---- variants -------------------------------------------------------------------------

    /** @param array<string, mixed> $data */
    public function createVariant(User $actor, string $productId, array $data): ProductVariant
    {
        return $this->guardSku(fn () => DB::transaction(function () use ($actor, $productId, $data) {
            Product::query()->whereKey($productId)->lockForUpdate()->first() ?? throw new NotFound('Product not found.');

            $ids = $data['attribute_value_ids'] ?? [];
            $this->assertCombinationFree($productId, $ids, null);

            $variant = $this->insertVariant($productId, $data);
            $this->record($actor, 'product_variant', $variant->id, 'variant_created', null, ['product_id' => $productId, 'sku' => $variant->sku]);

            return $variant;
        }));
    }

    /** @param array<string, mixed> $changes price, compare_at_price, sku, low_stock_threshold, is_active, attribute_value_ids */
    public function updateVariant(User $actor, string $id, array $changes): ProductVariant
    {
        return $this->guardSku(fn () => DB::transaction(function () use ($actor, $id, $changes) {
            $variant = ProductVariant::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Variant not found.');
            Product::query()->whereKey($variant->product_id)->lockForUpdate()->first();

            $valueIds = null;
            if (array_key_exists('attribute_value_ids', $changes)) {
                $valueIds = $changes['attribute_value_ids'];
                unset($changes['attribute_value_ids']);
                $this->assertCombinationFree($variant->product_id, $valueIds, $variant->id);
            }
            if (array_key_exists('sku', $changes)) {
                $changes['sku'] = $this->blank($changes['sku']);
            }

            $before = $variant->only(array_keys($changes));
            $variant->forceFill($changes)->save();
            if ($valueIds !== null) {
                $variant->attributeValues()->sync($valueIds);
            }

            $after = $variant->only(array_keys($changes));
            if ($before !== $after || $valueIds !== null) {
                $this->record($actor, 'product_variant', $id, 'variant_updated', $this->plain($before), $this->plain($after) + ($valueIds !== null ? ['attribute_value_ids' => $valueIds] : []));
            }

            return $variant;
        }));
    }

    /** 409 LAST_VARIANT (a product keeps one) or VARIANT_REFERENCED (an order used it). */
    public function deleteVariant(User $actor, string $id): void
    {
        DB::transaction(function () use ($actor, $id) {
            $variant = ProductVariant::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Variant not found.');
            Product::query()->whereKey($variant->product_id)->lockForUpdate()->first();

            if (ProductVariant::query()->where('product_id', $variant->product_id)->count() <= 1) {
                throw Conflict::withCode('LAST_VARIANT', 'A product must keep at least one variant.');
            }
            if (DB::table('order_items')->where('product_variant_id', $id)->exists()) {
                throw Conflict::withCode('VARIANT_REFERENCED', 'An order used this variant, so it cannot be deleted. Make it inactive instead.');
            }

            DB::table('cart_items')->where('product_variant_id', $id)->delete();
            $variant->delete();
            $this->record($actor, 'product_variant', $id, 'variant_deleted', ['product_id' => $variant->product_id, 'sku' => $variant->sku], null);
        });
    }

    /** Manual stock edit: the reason is mandatory and audited with the previous and new quantity. */
    public function adjustStock(User $actor, string $variantId, int $quantity, string $reason): ProductVariant
    {
        $result = $this->inventory->adjustStock($variantId, $quantity, $reason, $actor->id);
        if ($result === null) {
            throw new NotFound('Variant not found.');
        }

        return ProductVariant::query()->findOrFail($variantId);
    }

    // ---- helpers --------------------------------------------------------------------------

    /** @param array<string, mixed> $data */
    private function insertVariant(string $productId, array $data): ProductVariant
    {
        $ids = array_values(array_unique($data['attribute_value_ids'] ?? []));
        $this->assertValuesExist($ids);

        $variant = ProductVariant::query()->create([
            'product_id' => $productId,
            'sku' => $this->blank($data['sku'] ?? null),
            'price' => $data['price'] ?? null,
            'compare_at_price' => $data['compare_at_price'] ?? null,
            'stock_quantity' => $data['stock_quantity'] ?? 0,
            'low_stock_threshold' => $data['low_stock_threshold'] ?? 5,
            'is_active' => true,
        ]);
        if ($ids !== []) {
            $variant->attributeValues()->attach($ids);
        }

        return $variant;
    }

    private function assertCategoryUsable(string $categoryId, bool $acknowledged): void
    {
        $category = Category::query()->find($categoryId) ?? throw $this->invalid('category_id', 'The category does not exist.');
        if ($category->status !== ProductStatus::ACTIVE && ! $acknowledged) {
            throw $this->invalid('category_id', 'This category is inactive, so the product would stay hidden. Tick the box to confirm.');
        }
    }

    /** @param list<string> $ids */
    private function assertValuesExist(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $found = DB::table('product_attribute_values')->whereIn('id', $ids)->count();
        if ($found !== count($ids)) {
            throw $this->invalid('attribute_value_ids', 'One or more attribute values do not exist.');
        }
    }

    /** Within one request payload: no two variants may share a combination ("Black / M" is one variant). */
    private function assertDistinctCombinations(array $combinations): void
    {
        $seen = [];
        foreach ($combinations as $ids) {
            $key = $this->combinationKey($ids);
            if (isset($seen[$key])) {
                throw Conflict::withCode('VARIANT_COMBINATION_EXISTS', 'Two variants have the same attribute combination.');
            }
            $seen[$key] = true;
        }
    }

    /** Against the product's stored variants (the one being edited is excluded). */
    private function assertCombinationFree(string $productId, array $ids, ?string $exceptVariantId): void
    {
        $this->assertValuesExist(array_values(array_unique($ids)));
        $key = $this->combinationKey($ids);

        $existing = DB::table('product_variants as v')
            ->leftJoin('product_variant_values as pvv', 'pvv.variant_id', '=', 'v.id')
            ->where('v.product_id', $productId)
            ->when($exceptVariantId, fn ($q) => $q->where('v.id', '!=', $exceptVariantId))
            ->get(['v.id as variant_id', 'pvv.attribute_value_id'])
            ->groupBy('variant_id');

        foreach ($existing as $rows) {
            if ($this->combinationKey($rows->pluck('attribute_value_id')->filter()->all()) === $key) {
                throw Conflict::withCode('VARIANT_COMBINATION_EXISTS', 'A variant with this attribute combination already exists on this product.');
            }
        }
    }

    private function combinationKey(array $ids): string
    {
        $ids = array_values(array_unique(array_map('strval', $ids)));
        sort($ids, SORT_STRING);

        return implode(',', $ids);
    }

    /** Turn a duplicate SKU (product or variant) into a clear conflict instead of a database error. */
    private function guardSku(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'products_sku_key') || str_contains($e->getMessage(), 'product_variants_sku_key')) {
                throw Conflict::withCode('SKU_EXISTS', 'That SKU is already used by another product or variant.');
            }
            throw $e;
        }
    }

    private function cleanDescription(?string $description): ?string
    {
        if ($description === null) {
            return null;
        }
        $clean = HtmlSanitizer::clean($description);

        return $clean === '' ? null : $clean;
    }

    private function blank(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }

    private function invalid(string $field, string $message): ValidationFailed
    {
        return new ValidationFailed($message, [['field' => $field, 'message' => $message]]);
    }

    /** Audit values hold plain scalars only (enums become their value). */
    private function plain(array $values): array
    {
        return array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : $v, $values);
    }

    private function record(User $actor, string $type, string $id, string $action, ?array $previous, ?array $new): void
    {
        $this->audit->append([
            'entity_type' => $type,
            'entity_id' => $id,
            'action' => $action,
            'previous_value' => $previous,
            'new_value' => $new,
            'actor_user_id' => $actor->id,
            'actor_type' => ActorType::USER,
        ]);
    }
}
