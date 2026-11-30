<?php

namespace App\Services\Fraud\Providers;

use App\Enums\RiskLevel;

/**
 * What a provider says about one phone number (spec 16). A field the provider did not return is null, never 0 (§7.5).
 * `raw` is stored for audit and never sent to the browser (§7.6, §7.8).
 */
final readonly class RiskCheckResult
{
    /** @param array<mixed> $raw */
    public function __construct(
        public RiskLevel $riskLevel,
        public ?string $riskScore,
        public ?int $totalOrders,
        public ?int $successfulOrders,
        public ?int $returnedOrders,
        public array $raw,
    ) {}
}
