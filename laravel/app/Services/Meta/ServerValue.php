<?php

namespace App\Services\Meta;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\Money;

/**
 * Server-side monetary value for browser-initiated events (10-coupon 8.31, 8.16): the browser sends only ids and integer
 * quantities, and prices come from the catalogue. An id may be a variant id or a product id; unknown ids are dropped.
 * The price is the variant's own price when set, else the product base price.
 */
final class ServerValue
{
    /**
     * @param  list<array{id: string, quantity: int}>  $contents
     * @return array{contents: list<array{id: string, quantity: int, item_price: float}>, value: float}|null
     */
    public function resolveContents(array $contents): ?array
    {
        if ($contents === []) {
            return null;
        }
        $ids = array_values(array_unique(array_map(fn ($c) => (string) $c['id'], $contents)));

        $prices = [];
        foreach (ProductVariant::query()->with('product:id,base_price')->whereIn('id', $ids)->get(['id', 'product_id', 'price']) as $variant) {
            $prices[$variant->id] = (string) ($variant->price ?? $variant->product?->base_price);
        }
        foreach (Product::query()->whereIn('id', array_values(array_diff($ids, array_keys($prices))))->get(['id', 'base_price']) as $product) {
            $prices[$product->id] = (string) $product->base_price;
        }

        $resolved = [];
        $minor = 0;
        foreach ($contents as $line) {
            $unit = $prices[$line['id']] ?? null;
            if ($unit === null) {
                continue;
            }
            $resolved[] = ['id' => $line['id'], 'quantity' => (int) $line['quantity'], 'item_price' => (float) $unit];
            $minor += Money::toMinor($unit) * (int) $line['quantity'];
        }

        return $resolved === [] ? null : ['contents' => $resolved, 'value' => (float) Money::fromMinor($minor)];
    }
}
