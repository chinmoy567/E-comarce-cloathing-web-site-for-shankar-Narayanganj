<?php

namespace App\Services\Cart;

use App\Models\ProductImage;
use App\Services\Catalogue\ProductImageService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * The single place a cart becomes priced lines (spec 09). The cart page, the JSON API, coupon
 * validation (spec 10) and order creation (spec 11) all read through here, so they always price from
 * the same inputs. Prices are joined from the catalogue on every call: cart_items has no price column.
 * Price precedence is product_variants.price, else products.base_price; compare_at_price is never used.
 */
final class CartPricingService
{
    public function __construct(private readonly ProductImageService $images) {}

    /** Lines (ids, quantity, unit price, line total), merchandise subtotal and unavailable lines. */
    public function resolveCartForPricing(string $cartId): PricedCart
    {
        return $this->build($this->rows($cartId))['priced'];
    }

    /**
     * The CartResponse the API returns and the cart page renders.
     *
     * @return array{lines: list<array<string, mixed>>, itemCount: int, merchandiseSubtotal: string, hasUnavailableLines: bool, currency: string}
     */
    public function view(string $cartId): array
    {
        $rows = $this->rows($cartId);
        $built = $this->build($rows);
        $images = $this->primaryImages(array_column($rows, 'product_id'));

        $lines = [];
        $itemCount = 0;
        foreach ($rows as $i => $row) {
            $itemCount += (int) $row['quantity'];
            $lines[] = [
                'variantId' => $row['variant_id'],
                'productSlug' => $row['product_slug'],
                'productName' => $row['product_name'],
                'variantLabel' => (string) ($row['variant_label'] ?? ''),
                'image' => $images[$row['product_id']] ?? null,
                'unitPrice' => $built['lines'][$i]['unit_price'],
                'quantity' => (int) $row['quantity'],
                'lineTotal' => $built['lines'][$i]['line_total'],
                'availability' => $built['availability'][$i],
                'availableQuantity' => $built['availability'][$i] === 'OUT_OF_STOCK' ? (int) $row['stock_quantity'] : null,
            ];
        }

        return [
            'lines' => $lines,
            'itemCount' => $itemCount,
            'merchandiseSubtotal' => $built['priced']->merchandiseSubtotal,
            'hasUnavailableLines' => $built['priced']->unavailable !== [],
            'currency' => 'BDT',
        ];
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $cartId): array
    {
        $label = "(SELECT GROUP_CONCAT(pav.value ORDER BY pa.display_order, pav.display_order SEPARATOR ' / ')
                     FROM product_variant_values vv
                     JOIN product_attribute_values pav ON pav.id = vv.attribute_value_id
                     JOIN product_attributes pa ON pa.id = pav.attribute_id
                    WHERE vv.variant_id = v.id)";

        // One query, no N+1. A line is purchasable only while its variant, product, category and
        // parent category are all active (the same rule as Product::scopeVisibleOnStorefront).
        return DB::table('cart_items as ci')
            ->join('product_variants as v', 'v.id', '=', 'ci.product_variant_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->join('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('categories as pc', 'pc.id', '=', 'c.parent_id')
            ->where('ci.cart_id', $cartId)
            ->orderBy('ci.added_at')->orderBy('ci.id')
            ->selectRaw("v.id as variant_id, p.id as product_id, p.category_id, p.slug as product_slug, p.name as product_name,
                COALESCE(v.price, p.base_price) as unit_price, ci.quantity, v.stock_quantity,
                (v.is_active = 1 AND p.status = 'ACTIVE' AND c.status = 'ACTIVE' AND (c.parent_id IS NULL OR pc.status = 'ACTIVE')) as purchasable,
                {$label} as variant_label")
            ->get()->map(fn ($r) => (array) $r)->all();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{priced: PricedCart, lines: list<array{unit_price: string, line_total: string}>, availability: list<string>}
     */
    private function build(array $rows): array
    {
        $subtotal = 0;
        $priced = [];
        $money = [];
        $availability = [];
        $unavailable = [];

        foreach ($rows as $row) {
            $unit = Money::toMinor((string) $row['unit_price']);
            $total = $unit * (int) $row['quantity'];
            $subtotal += $total;

            $state = 'AVAILABLE';
            if (! (bool) $row['purchasable']) {
                $state = 'UNAVAILABLE';
            } elseif ((int) $row['stock_quantity'] < (int) $row['quantity']) {
                $state = 'OUT_OF_STOCK';
            }
            if ($state !== 'AVAILABLE') {
                $unavailable[] = [
                    'variant_id' => $row['variant_id'],
                    'reason' => $state,
                    'available' => (bool) $row['purchasable'] ? (int) $row['stock_quantity'] : 0,
                ];
            }

            $money[] = ['unit_price' => Money::fromMinor($unit), 'line_total' => Money::fromMinor($total)];
            $availability[] = $state;
            $priced[] = [
                'variant_id' => $row['variant_id'],
                'product_id' => $row['product_id'],
                'category_id' => $row['category_id'],
                'quantity' => (int) $row['quantity'],
                'unit_price' => Money::fromMinor($unit),
                'line_total' => Money::fromMinor($total),
                // Snapshotted onto order lines (spec 11); the coupon engine ignores them.
                'product_name' => (string) $row['product_name'],
                'variant_label' => $row['variant_label'] === null ? null : (string) $row['variant_label'],
            ];
        }

        return [
            'priced' => new PricedCart($priced, Money::fromMinor($subtotal), $unavailable),
            'lines' => $money,
            'availability' => $availability,
        ];
    }

    /**
     * @param  list<string>  $productIds
     * @return array<string, array{url: string, altText: ?string}>
     */
    private function primaryImages(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $out = [];
        $images = ProductImage::query()->whereIn('product_id', array_unique($productIds))->with('storageObject')
            ->orderByDesc('is_primary')->orderBy('display_order')->get();
        foreach ($images as $image) {
            if (! isset($out[$image->product_id])) {
                $p = $this->images->present($image);
                $out[$image->product_id] = ['url' => $p['url'], 'altText' => $p['altText']];
            }
        }

        return $out;
    }
}
