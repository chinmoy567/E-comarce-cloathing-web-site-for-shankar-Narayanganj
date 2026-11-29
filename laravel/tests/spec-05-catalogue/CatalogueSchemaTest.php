<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\RawSql;

/*
| Port of legacy spec-05-catalogue/catalogue.schema.test.ts (spec 05 acceptance
| 6 and 14, test 5), plus the catalogue delete guards. Raw SQL, so the claim is
| that the database refuses the row whatever the application does. The second
| primary image case is in spec-23-conversion/GeneratedColumnUniquesTest.
*/

uses(RefreshDatabase::class);

it('rejects a direct UPDATE that would leave stock_quantity negative', function () {
    $variant = ProductVariant::factory()->create(['stock_quantity' => 0]);

    RawSql::assertRejected(
        fn () => DB::table('product_variants')->where('id', $variant->id)->update(['stock_quantity' => -1]),
        RawSql::CHECK_VIOLATION,
        'product_variants_stock_quantity_check',
    );
});

it('rejects an INSERT with a negative stock_quantity', function () {
    $product = Product::factory()->create();

    RawSql::assertRejected(
        fn () => RawSql::insertRow('product_variants', ['product_id' => $product->id, 'stock_quantity' => -5]),
        RawSql::CHECK_VIOLATION,
        'product_variants_stock_quantity_check',
    );
});

it('has no out_of_stock column on products or variants (it is derived, never stored)', function (string $table) {
    expect(Schema::hasColumn($table, 'out_of_stock'))->toBeFalse();
})->with(['products', 'product_variants']);

it('has no OUT_OF_STOCK product status', function () {
    $category = Category::factory()->create();

    RawSql::assertRejected(fn () => RawSql::insertRow('products', [
        'category_id' => $category->id, 'name' => 'x', 'slug' => 'x', 'base_price' => 10, 'status' => 'OUT_OF_STOCK',
    ]), RawSql::CHECK_VIOLATION, 'products_status_check');
});

it('rejects a compare_at_price below base_price', function () {
    $category = Category::factory()->create();

    RawSql::assertRejected(fn () => RawSql::insertRow('products', [
        'category_id' => $category->id, 'name' => 'Bad Compare', 'slug' => 'bad-compare', 'base_price' => 100, 'compare_at_price' => 50,
    ]), RawSql::CHECK_VIOLATION, 'products_compare_at_price_check');
});

it('rejects a category whose parent is itself', function () {
    $category = Category::factory()->create();

    RawSql::assertRejected(
        fn () => DB::table('categories')->where('id', $category->id)->update(['parent_id' => $category->id]),
        RawSql::CHECK_VIOLATION,
        'categories_parent_not_self',
    );
});

it('refuses to delete a category that still has products or children', function () {
    $parent = Category::factory()->create();
    Category::factory()->create(['parent_id' => $parent->id]);
    $withProduct = Product::factory()->create()->category_id;

    RawSql::assertRejected(fn () => DB::table('categories')->where('id', $parent->id)->delete(), RawSql::FK_ROW_REFERENCED, 'categories_parent_id_fkey');
    RawSql::assertRejected(fn () => DB::table('categories')->where('id', $withProduct)->delete(), RawSql::FK_ROW_REFERENCED, 'products_category_id_fkey');
});

it('refuses to delete an attribute value a variant uses, and one attribute value twice', function () {
    $attribute = ProductAttribute::factory()->create();
    $value = RawSql::insertRow('product_attribute_values', ['attribute_id' => $attribute->id, 'value' => 'M']);
    $variant = ProductVariant::factory()->create();
    DB::table('product_variant_values')->insert(['variant_id' => $variant->id, 'attribute_value_id' => $value]);

    RawSql::assertRejected(fn () => DB::table('product_attribute_values')->where('id', $value)->delete(), RawSql::FK_ROW_REFERENCED, 'product_variant_values_attribute_value_id_fkey');
    RawSql::assertRejected(fn () => RawSql::insertRow('product_attribute_values', ['attribute_id' => $attribute->id, 'value' => 'M']), RawSql::DUPLICATE_KEY, 'product_attribute_values_attribute_id_value_key');
});

it('cascades a product delete to its variants and their attribute links', function () {
    $variant = ProductVariant::factory()->create();
    $attribute = ProductAttribute::factory()->create();
    $value = RawSql::insertRow('product_attribute_values', ['attribute_id' => $attribute->id, 'value' => 'L']);
    DB::table('product_variant_values')->insert(['variant_id' => $variant->id, 'attribute_value_id' => $value]);

    DB::table('products')->where('id', $variant->product_id)->delete();

    expect(DB::table('product_variants')->count())->toBe(0)
        ->and(DB::table('product_variant_values')->count())->toBe(0);
});

it('refuses to delete a variant that is in a cart', function () {
    $variant = ProductVariant::factory()->create();
    $cart = RawSql::insertRow('carts', ['token_hash' => str_repeat('a', 64)]);
    RawSql::insertRow('cart_items', ['cart_id' => $cart, 'product_variant_id' => $variant->id, 'quantity' => 1]);

    RawSql::assertRejected(fn () => DB::table('product_variants')->where('id', $variant->id)->delete(), RawSql::FK_ROW_REFERENCED, 'cart_items_variant_fkey');
});
