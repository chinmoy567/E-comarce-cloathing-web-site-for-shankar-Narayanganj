<?php

namespace App\Services\Catalogue;

/**
 * Outcome of InventoryService::decrementStock(). A shortage is a normal result, not an
 * exception: spec 12 uses the shortfall list to tell the Admin/Manager why a confirmation failed.
 */
final class StockResult
{
    /** @param list<array{variant_id: string, available: int, requested: int}> $insufficient */
    private function __construct(public readonly array $insufficient) {}

    public static function ok(): self
    {
        return new self([]);
    }

    /** @param list<array{variant_id: string, available: int, requested: int}> $insufficient */
    public static function insufficient(array $insufficient): self
    {
        return new self($insufficient);
    }

    public function isOk(): bool
    {
        return $this->insufficient === [];
    }
}
