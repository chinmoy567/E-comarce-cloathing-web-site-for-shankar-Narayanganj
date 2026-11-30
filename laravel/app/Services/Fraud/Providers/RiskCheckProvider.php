<?php

namespace App\Services\Fraud\Providers;

interface RiskCheckProvider
{
    /** Stored in customer_risk_checks.provider. */
    public function key(): string;

    public function isConfigured(): bool;

    /**
     * @param  string  $normalizedPhone  the only thing ever sent to the provider (§7.9)
     *
     * @throws RiskProviderException
     */
    public function check(string $normalizedPhone): RiskCheckResult;
}
