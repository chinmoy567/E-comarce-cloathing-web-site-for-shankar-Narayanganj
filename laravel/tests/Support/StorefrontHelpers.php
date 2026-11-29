<?php

namespace Tests\Support;

use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeValue;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Services\Catalogue\PublicProductService;
use App\Support\WhatsAppLink;
use Illuminate\Support\Facades\Cache;

/** Shared builders for the storefront tests (spec 07, spec 19). Use with `uses(StorefrontHelpers::class)`. */
trait StorefrontHelpers
{
    protected function resetStorefrontState(): void
    {
        Cache::flush();
        PublicProductService::forgetCaches();
        WhatsAppLink::flush();
        config(['site.url' => 'https://frabrilike.com', 'site.whatsapp_number' => null]);
    }

    /** A visible product with one default variant. $stock 0 makes it out of stock. */
    protected function makeProduct(array $product = [], int $stock = 5, ?Category $category = null, array $variant = []): Product
    {
        $category ??= Category::factory()->create();
        $p = Product::factory()->create(['category_id' => $category->id] + $product);
        ProductVariant::factory()->create(['product_id' => $p->id, 'stock_quantity' => $stock] + $variant);

        return $p->refresh();
    }

    /** A product with Size and Colour options and the given [size, colour, stock] variants. */
    protected function makeVariantProduct(array $product, array $rows): Product
    {
        $p = Product::factory()->create(['category_id' => Category::factory()->create()->id] + $product);
        $size = ProductAttribute::factory()->create(['type' => 'SIZE', 'name' => 'Size '.uniqid()]);
        $colour = ProductAttribute::factory()->create(['type' => 'COLOUR', 'name' => 'Colour '.uniqid()]);
        $values = [];
        foreach ($rows as [$s, $c, $stock]) {
            $sv = $values[$s] ??= ProductAttributeValue::query()->create(['attribute_id' => $size->id, 'value' => $s]);
            $cv = $values[$c] ??= ProductAttributeValue::query()->create(['attribute_id' => $colour->id, 'value' => $c]);
            $v = ProductVariant::factory()->create(['product_id' => $p->id, 'stock_quantity' => $stock]);
            $v->attributeValues()->attach([$sv->id, $cv->id]);
        }

        return $p->refresh();
    }

    protected function withImage(Product $product, string $alt = 'A photo'): ProductImage
    {
        return ProductImage::factory()->primary()->create(['product_id' => $product->id, 'alt_text' => $alt]);
    }

    protected function inactive(): array
    {
        return ['status' => ProductStatus::INACTIVE];
    }
}
