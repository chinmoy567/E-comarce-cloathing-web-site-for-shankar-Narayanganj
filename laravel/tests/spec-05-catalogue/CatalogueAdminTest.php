<?php

use App\Enums\ProductStatus;
use App\Models\AuditLog;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeValue;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Catalogue\ProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\StaffHelpers;

/*
| Spec 05 through the real routes, middleware, Form Requests, services and database (port of legacy
| spec-05-catalogue/catalogue.api.test.ts and catalogue.service.test.ts). Tests 6-14, acceptance 2-7,
| 13, 15-18. Only the permission gates are overridden, to prove which key a route checks (test 9).
*/

uses(RefreshDatabase::class, StaffHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
    $this->category = Category::factory()->create();
    $this->size = ProductAttribute::factory()->create(['name' => 'Size']);
    $this->sizeM = ProductAttributeValue::factory()->create(['attribute_id' => $this->size->id, 'value' => 'M']);
    $this->sizeL = ProductAttributeValue::factory()->create(['attribute_id' => $this->size->id, 'value' => 'L']);
});

/** A valid product payload with one default variant; $override replaces top-level keys. */
function productPayload(Category $category, array $override = []): array
{
    return array_merge([
        'category_id' => $category->id,
        'name' => 'Cotton Panjabi',
        'base_price' => '1250.50',
        'variants' => [['stock_quantity' => 7, 'attribute_value_ids' => []]],
    ], $override);
}

function makeProduct(array $state = [], int $stock = 5): Product
{
    $product = Product::factory()->create($state);
    ProductVariant::factory()->create(['product_id' => $product->id, 'stock_quantity' => $stock]);

    return $product;
}

describe('permission matrix (§5.18, test 8)', function () {
    $pages = [
        'category.manage' => ['get', 'admin.catalogue.categories.index'],
        'product.attribute.manage' => ['get', 'admin.catalogue.attributes.index'],
        'product.update' => ['get', 'admin.catalogue.products.index'],
        'product.create' => ['get', 'admin.catalogue.products.create'],
    ];

    it('redirects a signed-out visitor to the admin login', function () {
        $this->get(route('admin.catalogue.products.index'))->assertRedirect(route('admin.login'));
        $this->post(route('admin.catalogue.products.store'), [])->assertRedirect(route('admin.login'));
    });

    it('refuses a customer-only session', function () {
        $customer = User::factory()->customer()->create();

        $this->actingAs($customer, 'web')->get(route('admin.catalogue.products.index'))->assertRedirect(route('admin.login'));
    });

    it('lets a Manager open each page whose row is Yes, and refuses it once that exact key is gone', function (string $key, string $method, string $name) {
        $this->asStaff($this->manager)->{$method}(route($name))->assertOk();

        Gate::define($key, fn () => false); // "revoke" this one key only
        $this->asStaff($this->manager)->{$method}(route($name))->assertForbidden();
    })->with(collect($pages)->map(fn ($r, $k) => [$k, $r[0], $r[1]])->values()->all());

    it('product.delete is an Assigned row: refused until granted, then allowed (acceptance 4)', function () {
        $product = makeProduct();

        $this->asStaff($this->manager)->delete(route('admin.catalogue.products.destroy', $product->id))->assertForbidden();
        expect(Product::query()->whereKey($product->id)->exists())->toBeTrue();

        app(PermissionService::class)->grant($this->manager->id, 'product.delete', $this->admin->id);
        $this->asStaff($this->manager)->delete(route('admin.catalogue.products.destroy', $product->id))->assertRedirect(route('admin.catalogue.products.index'));
        expect(Product::query()->whereKey($product->id)->exists())->toBeFalse();
    });

    it('checks the correct distinct key on each write route (test 9)', function (string $key, string $method, string $name, string $param, array $payload) {
        $product = makeProduct();
        $variant = $product->variants()->first();
        $ids = ['product' => $product->id, 'variant' => $variant->id];
        $url = route($name, [$param => $ids[$param]]);

        Gate::define($key, fn () => false);

        $this->asStaff($this->manager)->{$method}($url, $payload)->assertForbidden();
    })->with([
        'price' => ['product.price.manage', 'patch', 'admin.catalogue.products.price', 'product', ['base_price' => '10.00', 'compare_at_price' => null]],
        'visibility' => ['product.visibility.manage', 'patch', 'admin.catalogue.products.visibility', 'product', ['status' => 'ACTIVE']],
        'stock' => ['inventory.manage', 'patch', 'admin.catalogue.variants.stock', 'variant', ['stock_quantity' => 3, 'reason' => 'recount']],
        'variant edit' => ['product.variant.manage', 'patch', 'admin.catalogue.variants.update', 'variant', ['sku' => 'X-1']],
        'variant add' => ['product.variant.manage', 'post', 'admin.catalogue.variants.store', 'product', ['stock_quantity' => 1]],
        'product edit' => ['product.update', 'patch', 'admin.catalogue.products.update', 'product', ['name' => 'New']],
        'product create' => ['product.create', 'post', 'admin.catalogue.products.store', 'product', []],
        'category' => ['category.manage', 'post', 'admin.catalogue.categories.store', 'product', ['name' => 'X']],
        'attribute' => ['product.attribute.manage', 'post', 'admin.catalogue.attributes.store', 'product', ['name' => 'X', 'type' => 'SIZE']],
    ]);

    it('lets a holder of only price/visibility/stock change just that thing', function () {
        $product = makeProduct(['status' => ProductStatus::INACTIVE]);
        $variant = $product->variants()->first();
        Gate::define('product.update', fn () => false); // not allowed to edit details...

        $staff = $this->asStaff($this->manager);
        $staff->patch(route('admin.catalogue.products.price', $product->id), ['base_price' => '99.00', 'compare_at_price' => null])->assertRedirect();
        $staff->patch(route('admin.catalogue.products.visibility', $product->id), ['status' => 'ACTIVE'])->assertRedirect();
        $staff->patch(route('admin.catalogue.variants.stock', $variant->id), ['stock_quantity' => 9, 'reason' => 'recount'])->assertRedirect();
        $staff->patch(route('admin.catalogue.products.update', $product->id), ['name' => 'Renamed'])->assertForbidden();

        expect($product->fresh()->base_price)->toBe('99.00')->and($product->fresh()->status)->toBe(ProductStatus::ACTIVE)
            ->and($variant->fresh()->stock_quantity)->toBe(9)->and($product->fresh()->name)->not->toBe('Renamed');
    });
});

describe('creating a product (acceptance 2, 3, 5; tests 7, 10, 11)', function () {
    it('creates an inactive product with a generated slug and its variants', function () {
        $res = $this->asStaff($this->manager)->post(route('admin.catalogue.products.store'), productPayload($this->category, [
            'variants' => [
                ['stock_quantity' => 3, 'attribute_value_ids' => [$this->sizeM->id]],
                ['stock_quantity' => 4, 'attribute_value_ids' => [$this->sizeL->id]],
            ],
        ]));

        $product = Product::query()->where('name', 'Cotton Panjabi')->firstOrFail();
        $res->assertRedirect(route('admin.catalogue.products.show', $product->id));
        expect($product->slug)->toBe('cotton-panjabi')
            ->and($product->status)->toBe(ProductStatus::INACTIVE)
            ->and($product->base_price)->toBe('1250.50')
            ->and($product->variants()->count())->toBe(2)
            ->and((int) $product->variants()->sum('stock_quantity'))->toBe(7)
            ->and($product->created_by)->toBe($this->manager->id);
    });

    it('gives a second product with the same name a -2 slug', function () {
        $staff = $this->asStaff($this->admin);
        $staff->post(route('admin.catalogue.products.store'), productPayload($this->category));
        $staff->post(route('admin.catalogue.products.store'), productPayload($this->category));

        expect(Product::query()->where('name', 'Cotton Panjabi')->orderBy('created_at')->pluck('slug')->sort()->values()->all())->toBe(['cotton-panjabi', 'cotton-panjabi-2']);
    });

    it('transliterates the slug and keeps it stable on rename (test 10)', function () {
        $this->asStaff($this->admin)->post(route('admin.catalogue.products.store'), productPayload($this->category, ['name' => 'Café Shirt!! (Blue)']));
        $product = Product::query()->firstOrFail();
        expect($product->slug)->toBe('cafe-shirt-blue');

        $this->asStaff($this->admin)->patch(route('admin.catalogue.products.update', $product->id), ['name' => 'Totally Different Name']);

        expect($product->fresh()->name)->toBe('Totally Different Name')->and($product->fresh()->slug)->toBe('cafe-shirt-blue');
    });

    it('rejects a client-supplied slug, status or unknown field instead of ignoring it (strict fields)', function (string $field, mixed $value) {
        $res = $this->asStaff($this->admin)->from(route('admin.catalogue.products.create'))
            ->post(route('admin.catalogue.products.store'), productPayload($this->category, [$field => $value]));

        $res->assertSessionHasErrors($field);
        expect(Product::query()->count())->toBe(0);
    })->with([['slug', 'steal-this-url'], ['status', 'ACTIVE'], ['out_of_stock', true], ['hack', 1]]);

    it('rejects price, status and stock fields on the general edit route (test 9)', function (string $field, mixed $value) {
        $product = makeProduct();

        $this->asStaff($this->admin)->patch(route('admin.catalogue.products.update', $product->id), [$field => $value])->assertSessionHasErrors($field);
    })->with([['base_price', '1.00'], ['status', 'INACTIVE'], ['stock_quantity', 5], ['slug', 'x']]);

    it('requires at least one variant, a price and a category that exists', function () {
        $staff = $this->asStaff($this->admin);

        $staff->post(route('admin.catalogue.products.store'), productPayload($this->category, ['variants' => []]))->assertSessionHasErrors('variants');
        $staff->post(route('admin.catalogue.products.store'), ['name' => 'X', 'category_id' => $this->category->id, 'variants' => [['stock_quantity' => 1]]])->assertSessionHasErrors('base_price');
        $staff->post(route('admin.catalogue.products.store'), productPayload($this->category, ['category_id' => (string) Str::uuid()]))->assertSessionHasErrors('category_id');
        expect(Product::query()->count())->toBe(0);
    });

    it('rejects more than two decimals, a negative price and a compare-at below the price', function (array $override, string $field) {
        $this->asStaff($this->admin)->post(route('admin.catalogue.products.store'), productPayload($this->category, $override))->assertSessionHasErrors($field);
    })->with([
        [['base_price' => '10.999'], 'base_price'],
        [['base_price' => '-5'], 'base_price'],
        [['base_price' => '100', 'compare_at_price' => '50'], 'compare_at_price'],
        [['variants' => [['stock_quantity' => -1]]], 'variants.0.stock_quantity'],
    ]);

    it('asks for confirmation before using an inactive category', function () {
        $inactive = Category::factory()->create(['status' => ProductStatus::INACTIVE]);
        $staff = $this->asStaff($this->admin);

        $staff->post(route('admin.catalogue.products.store'), productPayload($inactive))->assertSessionHasErrors('category_id');
        $staff->post(route('admin.catalogue.products.store'), productPayload($inactive, ['acknowledge_inactive_category' => '1']))->assertRedirect();

        expect(Product::query()->count())->toBe(1);
    });

    it('strips script tags and event handlers from the description before storing (acceptance 17, test 11)', function () {
        $this->asStaff($this->admin)->post(route('admin.catalogue.products.store'), productPayload($this->category, [
            'description' => '<p onclick="steal()">Soft <strong>cotton</strong></p><script>alert(1)</script><img src=x onerror=alert(2)>',
        ]));

        $description = Product::query()->firstOrFail()->description;
        expect($description)->toContain('Soft')->toContain('<strong>cotton</strong>')
            ->not->toContain('<script')->not->toContain('alert(1)')->not->toContain('onclick')->not->toContain('onerror');
    });

    it('allows Featured on an Inactive product: the two fields are independent (acceptance 5, test 7)', function () {
        $staff = $this->asStaff($this->admin);

        foreach ([[ProductStatus::INACTIVE, true], [ProductStatus::INACTIVE, false], [ProductStatus::ACTIVE, true], [ProductStatus::ACTIVE, false]] as [$status, $featured]) {
            $product = makeProduct(['status' => $status, 'is_featured' => ! $featured]);
            $staff->patch(route('admin.catalogue.products.update', $product->id), ['is_featured' => $featured ? '1' : '0'])->assertRedirect();

            expect($product->fresh()->is_featured)->toBe($featured)->and($product->fresh()->status)->toBe($status);
        }
    });

    it('rejects a duplicate SKU with a message, not an error page', function () {
        $staff = $this->asStaff($this->admin);
        $staff->post(route('admin.catalogue.products.store'), productPayload($this->category, ['sku' => 'PJ-1']));

        $staff->from(route('admin.catalogue.products.create'))->post(route('admin.catalogue.products.store'), productPayload($this->category, ['name' => 'Other', 'sku' => 'PJ-1']))
            ->assertRedirect(route('admin.catalogue.products.create'))->assertSessionHasErrors('catalogue');
        expect(Product::query()->count())->toBe(1);
    });

    it('rolls back the product when a variant is invalid, leaving nothing behind', function () {
        $res = $this->asStaff($this->admin)->post(route('admin.catalogue.products.store'), productPayload($this->category, [
            'variants' => [['stock_quantity' => 1, 'attribute_value_ids' => [(string) Str::uuid()]]],
        ]));

        $res->assertSessionHasErrors('attribute_value_ids');
        expect(Product::query()->count())->toBe(0);
    });
});

describe('out of stock is derived, never stored (acceptance 6, 7; test 6)', function () {
    it('has no out_of_stock column anywhere', function () {
        expect(Schema::hasColumn('products', 'out_of_stock'))->toBeFalse()->and(Schema::hasColumn('product_variants', 'out_of_stock'))->toBeFalse();
    });

    it('flips with stock alone, with no status write', function () {
        $product = makeProduct(['status' => ProductStatus::ACTIVE], stock: 0);
        $variant = $product->variants()->first();
        $service = fn () => app(ProductService::class)->find($product->id);

        expect($service()->isOutOfStock())->toBeTrue();

        $this->asStaff($this->manager)->patch(route('admin.catalogue.variants.stock', $variant->id), ['stock_quantity' => 4, 'reason' => 'restock'])->assertRedirect();

        expect($service()->isOutOfStock())->toBeFalse()->and($service()->totalStock())->toBe(4)
            ->and($product->fresh()->status)->toBe(ProductStatus::ACTIVE);
    });

    it('does not count retired variants towards stock', function () {
        $product = makeProduct(stock: 0);
        ProductVariant::factory()->create(['product_id' => $product->id, 'stock_quantity' => 9, 'is_active' => false]);

        expect(app(ProductService::class)->find($product->id)->isOutOfStock())->toBeTrue();
    });
});

describe('stock, price and visibility changes are audited (acceptance 13; test 13)', function () {
    it('refuses a stock edit with no reason', function () {
        $variant = makeProduct()->variants()->first();

        $this->asStaff($this->manager)->patch(route('admin.catalogue.variants.stock', $variant->id), ['stock_quantity' => 3])->assertSessionHasErrors('reason');
        expect($variant->fresh()->stock_quantity)->toBe(5);
    });

    it('rejects negative stock', function () {
        $variant = makeProduct()->variants()->first();

        $this->asStaff($this->manager)->patch(route('admin.catalogue.variants.stock', $variant->id), ['stock_quantity' => -1, 'reason' => 'oops'])->assertSessionHasErrors('stock_quantity');
    });

    it('records actor, previous and new stock and the reason', function () {
        $variant = makeProduct()->variants()->first();

        $this->asStaff($this->manager)->patch(route('admin.catalogue.variants.stock', $variant->id), ['stock_quantity' => 11, 'reason' => 'Supplier delivery']);

        $row = AuditLog::query()->where('entity_id', $variant->id)->where('action', 'stock_adjust')->firstOrFail();
        expect($row->previous_value)->toBe(['stock_quantity' => 5])->and($row->new_value)->toBe(['stock_quantity' => 11])
            ->and($row->reason)->toBe('Supplier delivery')->and($row->actor_user_id)->toBe($this->manager->id);
    });

    it('records the previous and new price', function () {
        $product = makeProduct(['base_price' => '100.00']);

        $this->asStaff($this->manager)->patch(route('admin.catalogue.products.price', $product->id), ['base_price' => '120.00', 'compare_at_price' => '150.00']);

        $row = AuditLog::query()->where('entity_id', $product->id)->where('action', 'price_updated')->firstOrFail();
        expect($row->previous_value)->toEqualCanonicalizing(['base_price' => '100.00', 'compare_at_price' => null])
            ->and($row->new_value)->toEqualCanonicalizing(['base_price' => '120.00', 'compare_at_price' => '150.00'])
            ->and($row->actor_user_id)->toBe($this->manager->id);
    });

    it('refuses a compare-at price below the price with a field message', function () {
        $product = makeProduct(['base_price' => '100.00']);

        $this->asStaff($this->manager)->patch(route('admin.catalogue.products.price', $product->id), ['base_price' => '100.00', 'compare_at_price' => '40.00'])
            ->assertSessionHasErrors('compare_at_price');
        expect($product->fresh()->compare_at_price)->toBeNull();
    });

    it('records visibility changes, and writes nothing when nothing changed', function () {
        $product = makeProduct(['status' => ProductStatus::INACTIVE]);
        $staff = $this->asStaff($this->manager);

        $staff->patch(route('admin.catalogue.products.visibility', $product->id), ['status' => 'ACTIVE'])->assertRedirect();
        $staff->patch(route('admin.catalogue.products.visibility', $product->id), ['status' => 'ACTIVE'])->assertRedirect();

        expect(AuditLog::query()->where('entity_id', $product->id)->where('action', 'visibility_updated')->count())->toBe(1)
            ->and($product->fresh()->status)->toBe(ProductStatus::ACTIVE);
    });

    it('rejects an OUT_OF_STOCK status', function () {
        $product = makeProduct();

        $this->asStaff($this->manager)->patch(route('admin.catalogue.products.visibility', $product->id), ['status' => 'OUT_OF_STOCK'])->assertSessionHasErrors('status');
    });
});

describe('variants (acceptance 16)', function () {
    it('answers 409-style for a second variant with the same attribute combination', function () {
        $product = makeProduct();
        $staff = $this->asStaff($this->admin);

        $staff->post(route('admin.catalogue.variants.store', $product->id), ['stock_quantity' => 1, 'attribute_value_ids' => [$this->sizeM->id]])->assertRedirect();
        $res = $staff->post(route('admin.catalogue.variants.store', $product->id), ['stock_quantity' => 2, 'attribute_value_ids' => [$this->sizeM->id]]);

        $res->assertSessionHasErrors('catalogue');
        expect(session('errors')->first('catalogue'))->toContain('already exists')->and($product->variants()->count())->toBe(2); // the default one + M
    });

    it('treats the same combination in a different order as a duplicate', function () {
        $color = ProductAttribute::factory()->create(['name' => 'Colour']);
        $black = ProductAttributeValue::factory()->create(['attribute_id' => $color->id, 'value' => 'Black']);
        $product = Product::factory()->create();
        $staff = $this->asStaff($this->admin);

        $staff->post(route('admin.catalogue.variants.store', $product->id), ['stock_quantity' => 1, 'attribute_value_ids' => [$black->id, $this->sizeM->id]]);
        $staff->post(route('admin.catalogue.variants.store', $product->id), ['stock_quantity' => 1, 'attribute_value_ids' => [$this->sizeM->id, $black->id]])->assertSessionHasErrors('catalogue');

        expect($product->variants()->count())->toBe(1);
    });

    it('rejects two identical variants inside one product create', function () {
        $res = $this->asStaff($this->admin)->post(route('admin.catalogue.products.store'), productPayload($this->category, [
            'variants' => [
                ['stock_quantity' => 1, 'attribute_value_ids' => [$this->sizeM->id]],
                ['stock_quantity' => 2, 'attribute_value_ids' => [$this->sizeM->id]],
            ],
        ]));

        $res->assertSessionHasErrors('catalogue');
        expect(Product::query()->count())->toBe(0);
    });

    it('lets a variant keep its own combination when edited', function () {
        $product = Product::factory()->create();
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
        $variant->attributeValues()->attach($this->sizeM->id);

        $this->asStaff($this->admin)->patch(route('admin.catalogue.variants.update', $variant->id), ['attribute_value_ids' => [$this->sizeM->id], 'sku' => 'M-1'])->assertSessionHasNoErrors();

        expect($variant->fresh()->sku)->toBe('M-1');
    });

    it('refuses to delete the last variant, and allows it once another exists', function () {
        $product = makeProduct();
        $only = $product->variants()->first();
        $staff = $this->asStaff($this->admin);

        $staff->delete(route('admin.catalogue.variants.destroy', $only->id))->assertSessionHasErrors('catalogue');
        expect($only->fresh())->not->toBeNull();

        $extra = ProductVariant::factory()->create(['product_id' => $product->id]);
        $staff->delete(route('admin.catalogue.variants.destroy', $extra->id))->assertSessionHasNoErrors();
        expect(ProductVariant::query()->whereKey($extra->id)->exists())->toBeFalse();
    });

    it('refuses to delete a variant an order used, and drops cart lines of a variant it deletes', function () {
        $product = makeProduct();
        $ordered = ProductVariant::factory()->create(['product_id' => $product->id]);
        OrderItem::factory()->create(['product_variant_id' => $ordered->id, 'product_id' => $product->id]);
        $carted = ProductVariant::factory()->create(['product_id' => $product->id]);
        CartItem::factory()->create(['product_variant_id' => $carted->id]);
        $staff = $this->asStaff($this->admin);

        $staff->delete(route('admin.catalogue.variants.destroy', $ordered->id))->assertSessionHasErrors('catalogue');
        expect($ordered->fresh())->not->toBeNull();

        $staff->delete(route('admin.catalogue.variants.destroy', $carted->id))->assertSessionHasNoErrors();
        expect(ProductVariant::query()->whereKey($carted->id)->exists())->toBeFalse()->and(CartItem::query()->where('product_variant_id', $carted->id)->exists())->toBeFalse();
    });

    it('does not let variant.manage alone change a variant price (price bypass)', function () {
        $variant = makeProduct()->variants()->first();
        Gate::define('product.price.manage', fn () => false);
        $staff = $this->asStaff($this->manager);

        $staff->patch(route('admin.catalogue.variants.update', $variant->id), ['price' => '1.00'])->assertForbidden();
        $staff->patch(route('admin.catalogue.variants.update', $variant->id), ['compare_at_price' => '9.00'])->assertForbidden();
        $staff->post(route('admin.catalogue.variants.store', $variant->product_id), ['stock_quantity' => 1, 'price' => '1.00'])->assertForbidden();
        $staff->patch(route('admin.catalogue.variants.update', $variant->id), ['sku' => 'OK-1'])->assertSessionHasNoErrors();

        expect($variant->fresh()->price)->toBeNull()->and($variant->fresh()->sku)->toBe('OK-1');
    });

    it('lets a holder of both keys set a variant price', function () {
        $variant = makeProduct()->variants()->first();

        $this->asStaff($this->manager)->patch(route('admin.catalogue.variants.update', $variant->id), ['price' => '77.50'])->assertSessionHasNoErrors();

        expect($variant->fresh()->price)->toBe('77.50');
    });

    it('does not let product.create alone set variant prices at creation', function () {
        Gate::define('product.price.manage', fn () => false);

        $this->asStaff($this->manager)->post(route('admin.catalogue.products.store'), productPayload($this->category, [
            'variants' => [['stock_quantity' => 1, 'price' => '5.00']],
        ]))->assertForbidden();

        expect(Product::query()->count())->toBe(0);
    });

    it('does not accept stock on the variant edit route', function () {
        $variant = makeProduct()->variants()->first();

        $this->asStaff($this->admin)->patch(route('admin.catalogue.variants.update', $variant->id), ['stock_quantity' => 999])->assertSessionHasErrors('stock_quantity');
        expect($variant->fresh()->stock_quantity)->toBe(5);
    });
});

describe('attributes', function () {
    it('creates an attribute and values, and refuses a duplicate value', function () {
        $staff = $this->asStaff($this->admin);

        $staff->post(route('admin.catalogue.attributes.store'), ['name' => 'Colour', 'type' => 'COLOUR'])->assertRedirect();
        $colour = ProductAttribute::query()->where('name', 'Colour')->firstOrFail();
        $staff->post(route('admin.catalogue.attributes.values.store', $colour->id), ['value' => 'Navy'])->assertRedirect();
        $staff->post(route('admin.catalogue.attributes.values.store', $colour->id), ['value' => 'Navy'])->assertSessionHasErrors('catalogue');

        expect($colour->values()->count())->toBe(1);
    });

    it('rejects an unknown attribute kind', function () {
        $this->asStaff($this->admin)->post(route('admin.catalogue.attributes.store'), ['name' => 'X', 'type' => 'WEIGHT'])->assertSessionHasErrors('type');
    });

    it('answers 409 while a variant uses a value, and removes it once nothing does', function () {
        $variant = makeProduct()->variants()->first();
        $variant->attributeValues()->attach($this->sizeM->id);
        $staff = $this->asStaff($this->admin);
        $url = route('admin.catalogue.attributes.values.destroy', [$this->size->id, $this->sizeM->id]);

        $staff->delete($url)->assertSessionHasErrors('catalogue');
        expect(ProductAttributeValue::query()->whereKey($this->sizeM->id)->exists())->toBeTrue();

        $variant->attributeValues()->detach($this->sizeM->id);
        $staff->delete($url)->assertSessionHasNoErrors();
        expect(ProductAttributeValue::query()->whereKey($this->sizeM->id)->exists())->toBeFalse();
    });

    it('returns 404 for a value under the wrong attribute', function () {
        $other = ProductAttribute::factory()->create();

        $this->asStaff($this->admin)->delete(route('admin.catalogue.attributes.values.destroy', [$other->id, $this->sizeM->id]))->assertNotFound();
    });
});

describe('categories (acceptance 15; test 12)', function () {
    it('creates a category with a generated slug, a subcategory, and sanitizes the description', function () {
        $staff = $this->asStaff($this->manager);

        $staff->post(route('admin.catalogue.categories.store'), ['name' => "Men's Wear", 'description' => '<p>Nice</p><script>alert(1)</script>'])->assertRedirect();
        $parent = Category::query()->where('name', "Men's Wear")->firstOrFail();
        $staff->post(route('admin.catalogue.categories.store'), ['name' => 'Panjabi', 'parent_id' => $parent->id])->assertRedirect();

        expect($parent->slug)->toBe('mens-wear')->and($parent->description)->toContain('Nice')->not->toContain('script')
            ->and(Category::query()->where('name', 'Panjabi')->firstOrFail()->parent_id)->toBe($parent->id);
    });

    it('strips scripts from a description on update too', function () {
        $this->asStaff($this->manager)->patch(route('admin.catalogue.categories.update', $this->category->id), ['description' => '<p>ok</p><script>x()</script>']);

        expect($this->category->fresh()->description)->toContain('ok')->not->toContain('script');
    });

    it('limits depth to two levels', function () {
        $child = Category::factory()->create(['parent_id' => $this->category->id]);

        $this->asStaff($this->admin)->post(route('admin.catalogue.categories.store'), ['name' => 'Too deep', 'parent_id' => $child->id])->assertSessionHasErrors('parent_id');
        expect(Category::query()->where('name', 'Too deep')->exists())->toBeFalse();
    });

    it('does not let a category with children become a subcategory, or its own parent', function () {
        Category::factory()->create(['parent_id' => $this->category->id]);
        $other = Category::factory()->create();
        $staff = $this->asStaff($this->admin);

        $staff->patch(route('admin.catalogue.categories.update', $this->category->id), ['parent_id' => $other->id])->assertSessionHasErrors('parent_id');
        $staff->patch(route('admin.catalogue.categories.update', $other->id), ['parent_id' => $other->id])->assertSessionHasErrors('parent_id');
        expect($this->category->fresh()->parent_id)->toBeNull();
    });

    it('keeps the slug when a category is renamed, and toggles Active/Inactive', function () {
        $slug = $this->category->slug;

        $this->asStaff($this->admin)->patch(route('admin.catalogue.categories.update', $this->category->id), ['name' => 'Renamed', 'status' => 'INACTIVE']);

        expect($this->category->fresh()->slug)->toBe($slug)->and($this->category->fresh()->status)->toBe(ProductStatus::INACTIVE);
    });

    it('answers CATEGORY_NOT_EMPTY for a category with products or children, and deletes an empty one', function () {
        $withProducts = Category::factory()->create();
        Product::factory()->create(['category_id' => $withProducts->id]);
        $withChild = Category::factory()->create();
        Category::factory()->create(['parent_id' => $withChild->id]);
        $empty = Category::factory()->create();
        $staff = $this->asStaff($this->admin);

        $staff->delete(route('admin.catalogue.categories.destroy', $withProducts->id))->assertSessionHasErrors('catalogue');
        $staff->delete(route('admin.catalogue.categories.destroy', $withChild->id))->assertSessionHasErrors('catalogue');
        $staff->delete(route('admin.catalogue.categories.destroy', $empty->id))->assertRedirect(route('admin.catalogue.categories.index'));

        expect(Category::query()->whereKey($withProducts->id)->exists())->toBeTrue()->and(Category::query()->whereKey($withChild->id)->exists())->toBeTrue()
            ->and(Category::query()->whereKey($empty->id)->exists())->toBeFalse();
    });

    it('audits create, update and delete', function () {
        $staff = $this->asStaff($this->admin);
        $staff->post(route('admin.catalogue.categories.store'), ['name' => 'Audited']);
        $category = Category::query()->where('name', 'Audited')->firstOrFail();
        $staff->patch(route('admin.catalogue.categories.update', $category->id), ['display_order' => 4]);
        $staff->delete(route('admin.catalogue.categories.destroy', $category->id));

        expect(AuditLog::query()->where('entity_id', $category->id)->orderBy('created_at')->pluck('action')->all())
            ->toBe(['category_created', 'category_updated', 'category_deleted']);
    });
});

describe('deleting products (test 12)', function () {
    it('deletes an unordered product with its variants, and audits it', function () {
        $product = makeProduct();
        $variantId = $product->variants()->first()->id;
        app(PermissionService::class)->grant($this->manager->id, 'product.delete', $this->admin->id);

        $this->asStaff($this->manager)->delete(route('admin.catalogue.products.destroy', $product->id))->assertRedirect(route('admin.catalogue.products.index'));

        expect(Product::query()->whereKey($product->id)->exists())->toBeFalse()->and(ProductVariant::query()->whereKey($variantId)->exists())->toBeFalse()
            ->and(AuditLog::query()->where('entity_id', $product->id)->where('action', 'product_deleted')->exists())->toBeTrue();
    });

    it('answers PRODUCT_REFERENCED for a product an order used, and keeps it', function () {
        $product = makeProduct();
        OrderItem::factory()->create(['product_variant_id' => $product->variants()->first()->id, 'product_id' => $product->id]);

        $res = $this->asStaff($this->admin)->delete(route('admin.catalogue.products.destroy', $product->id));

        $res->assertSessionHasErrors('catalogue');
        expect(session('errors')->first('catalogue'))->toContain('ordered')->and(Product::query()->whereKey($product->id)->exists())->toBeTrue();
    });

    it('drops cart lines of a deleted product instead of failing on them', function () {
        $product = makeProduct();
        CartItem::factory()->create(['product_variant_id' => $product->variants()->first()->id]);

        $this->asStaff($this->admin)->delete(route('admin.catalogue.products.destroy', $product->id))->assertSessionHasNoErrors();

        expect(Product::query()->whereKey($product->id)->exists())->toBeFalse()->and(CartItem::query()->count())->toBe(0);
    });
});

describe('the pages (acceptance 18; test 14)', function () {
    it('shows the product list, paginated and bounded by pageSize', function () {
        foreach (range(1, 5) as $_) {
            makeProduct();
        }

        $res = $this->asStaff($this->manager)->get(route('admin.catalogue.products.index', ['pageSize' => 2]))->assertOk();

        expect(substr_count($res->getContent(), 'data-testid="product-row"'))->toBe(2);
        $this->asStaff($this->manager)->get(route('admin.catalogue.products.index', ['pageSize' => 2, 'page' => 3]))->assertOk();
    });

    it('rejects a pageSize over 100 and an unknown query field', function () {
        $this->asStaff($this->manager)->get(route('admin.catalogue.products.index', ['pageSize' => 101]))->assertSessionHasErrors('pageSize');
        $this->asStaff($this->manager)->get(route('admin.catalogue.products.index', ['hack' => 1]))->assertSessionHasErrors('hack');
    });

    it('defaults to 20 rows a page', function () {
        foreach (range(1, 22) as $_) {
            makeProduct();
        }

        $res = $this->asStaff($this->manager)->get(route('admin.catalogue.products.index'))->assertOk();

        expect(substr_count($res->getContent(), 'data-testid="product-row"'))->toBe(20);
    });

    it('filters by search text, category, visibility and out of stock', function () {
        $shirt = makeProduct(['name' => 'Blue Shirt', 'status' => ProductStatus::ACTIVE]);
        $cap = makeProduct(['name' => 'Red Cap', 'status' => ProductStatus::INACTIVE], stock: 0);
        $staff = $this->asStaff($this->manager);

        $names = fn (array $q) => collect($staff->get(route('admin.catalogue.products.index', $q))->assertOk()->viewData('products')->items())->pluck('name')->sort()->values()->all();

        expect($names(['q' => 'shirt']))->toBe(['Blue Shirt'])
            ->and($names(['status' => 'INACTIVE']))->toBe(['Red Cap'])
            ->and($names(['stock' => 'out']))->toBe(['Red Cap'])
            ->and($names(['category_id' => $shirt->category_id]))->toBe(['Blue Shirt'])
            ->and($names(['q' => '%']))->toBe([]); // a LIKE wildcard is searched literally
    });

    it('shows the product editor with its variants, and 404 for an unknown or malformed id', function () {
        $product = makeProduct(['name' => 'Editor Test']);

        $this->asStaff($this->admin)->get(route('admin.catalogue.products.show', $product->id))->assertOk()->assertSee('Editor Test')->assertSee('Variants and stock');
        $this->asStaff($this->admin)->get(route('admin.catalogue.products.show', (string) Str::uuid()))->assertNotFound();
        $this->asStaff($this->admin)->get('/admin/catalogue/products/not-a-uuid')->assertNotFound();
    });

    it('hides price, visibility and stock controls from a user without those permissions, but the routes still refuse', function () {
        $product = makeProduct();
        foreach (['product.price.manage', 'product.visibility.manage', 'inventory.manage'] as $key) {
            Gate::define($key, fn () => false);
        }

        $res = $this->asStaff($this->manager)->get(route('admin.catalogue.products.show', $product->id))->assertOk();

        $res->assertDontSee(route('admin.catalogue.products.price', $product->id), false)
            ->assertDontSee(route('admin.catalogue.products.visibility', $product->id), false)
            ->assertDontSee('Save stock');
    });

    it('shows the create form, the category tree and the attributes page', function () {
        $this->asStaff($this->manager)->get(route('admin.catalogue.products.create'))->assertOk()->assertSee('Add product');
        $this->asStaff($this->manager)->get(route('admin.catalogue.categories.index'))->assertOk()->assertSee($this->category->name);
        $this->asStaff($this->manager)->get(route('admin.catalogue.attributes.index'))->assertOk()->assertSee('Size');
    });

    it('escapes product names in the list (stored-XSS check)', function () {
        makeProduct(['name' => '<script>alert(1)</script>']);

        $this->asStaff($this->manager)->get(route('admin.catalogue.products.index'))->assertOk()->assertDontSee('<script>alert(1)</script>', false);
    });
});

it('stores prices as exact decimals, never floats (test 4 style)', function () {
    $this->asStaff($this->admin)->post(route('admin.catalogue.products.store'), productPayload($this->category, ['base_price' => '0.10', 'compare_at_price' => '0.30']));

    expect(DB::table('products')->value('base_price'))->toBe('0.10')->and(DB::table('products')->value('compare_at_price'))->toBe('0.30');
});
