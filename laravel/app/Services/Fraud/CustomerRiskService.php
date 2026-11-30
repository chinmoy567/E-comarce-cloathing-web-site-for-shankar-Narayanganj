<?php

namespace App\Services\Fraud;

use App\Enums\ActorType;
use App\Enums\OrderStatus;
use App\Enums\RiskLevel;
use App\Exceptions\Conflict;
use App\Exceptions\NotFound;
use App\Exceptions\RateLimited;
use App\Exceptions\ServiceUnavailable;
use App\Exceptions\Unprocessable;
use App\Exceptions\ValidationFailed;
use App\Models\CustomerRiskCheck;
use App\Models\Order;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Fraud\Providers\RiskCheckProvider;
use App\Services\Fraud\Providers\RiskCheckResult;
use App\Services\Fraud\Providers\RiskProviderException;
use App\Support\Phone;
use App\Support\RateLimits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Customer risk check (spec 16, 09-fraud-risk-check §7). A review step, not a gate: it advises the Admin or Manager and never
 * blocks, holds, cancels or flags an order, and writes no order, payment or shipment status (§7.8, §7.11).
 *
 * The cache key is customer_id (§7.6), so one check serves every order of that customer, guest or registered alike.
 * get() never calls the provider; only run(), an explicit staff action, does. The provider lives under Fraud/ and
 * never touches Courier/ (§7.3).
 *
 * present() is the ONLY shape that leaves this class for the browser. It has no place for raw_result or any provider key.
 */
final class CustomerRiskService
{
    public const MSG_NEVER_CHECKED = 'No risk check has been run for this customer yet.';

    public const MSG_CHECK_FAILED = 'Risk check unavailable — please try again.';

    public const MSG_NO_HISTORY = 'No courier history found.';

    public const MSG_LEVEL_UNDETERMINED = 'A risk level could not be determined from the courier data.';

    public const MSG_BLOCKED = 'A new check can be run while the order is Confirmed or Processing.';

    public const MSG_BAD_PHONE = "This customer's phone number could not be checked.";

    public const MSG_UNCONFIGURED = 'Risk check is not configured.';

    /** The order statuses in which a fresh check may run, enforced on the server (§7.2). */
    private const CHECKABLE = [OrderStatus::CONFIRMED, OrderStatus::PROCESSING];

    public function __construct(private readonly RiskCheckProvider $provider, private readonly AuditLogger $audit) {}

    /**
     * The cached result for this order's customer, across all of their orders. Never calls the provider.
     *
     * @return array<string, mixed>
     */
    public function get(string $orderNumber): array
    {
        $order = $this->findOrder($orderNumber);

        return $this->present($this->latestFor($order->customer_id), $order);
    }

    /**
     * An explicit fresh check. One provider call, one new row, one audit entry. A provider failure is recorded as CHECK_FAILED and
     * returned as a normal result: it never changes the order (§7.8).
     *
     * @return array<string, mixed>
     */
    public function run(string $orderNumber, User $actor): array
    {
        $order = $this->findOrder($orderNumber);

        // 1. The status gate, on the server (§7.2).
        if (! $this->isCheckable($order)) {
            throw Conflict::withCode('RISK_CHECK_NOT_ALLOWED', self::MSG_BLOCKED);
        }

        // 2. Preconditions that cannot reach the provider come before the budget is spent, so they never cost it.
        try {
            $phone = Phone::normalize((string) $order->customer->phone_number);
        } catch (ValidationFailed) {
            throw Unprocessable::withCode('INVALID_PHONE_NUMBER', self::MSG_BAD_PHONE);
        }
        if (! $this->provider->isConfigured()) {
            throw ServiceUnavailable::withCode('RISK_PROVIDER_UNCONFIGURED', self::MSG_UNCONFIGURED);
        }

        // 3. Fresh checks are limited per customer (§7.6, §11.3).
        $this->spendBudget($order->customer_id);

        // 4. The provider call, outside any transaction. Only the normalized phone is sent (§7.9).
        try {
            $result = $this->provider->check($phone);
        } catch (RiskProviderException $e) {
            Log::warning('Customer risk check failed', ['order' => $order->order_number, 'reason' => $e->getMessage()] + $e->detail);
            $result = $this->failure($e);
        } catch (\Throwable $e) {
            Log::warning('Customer risk check failed', ['order' => $order->order_number, 'reason' => 'unexpected', 'type' => $e::class]);
            $result = $this->failure(new RiskProviderException('Risk provider call failed.'));
        }

        // 5. The row and its audit entry are written together (§7.6, §7.9). Append-only: nothing is updated in place.
        $row = DB::transaction(function () use ($order, $actor, $phone, $result) {
            $row = CustomerRiskCheck::query()->create([
                'customer_id' => $order->customer_id,
                'order_id' => $order->id,
                'phone_number' => $phone,
                'provider' => $this->provider->key(),
                'risk_score' => $result->riskScore,
                'risk_level' => $result->riskLevel,
                'total_orders' => $result->totalOrders,
                'successful_orders' => $result->successfulOrders,
                'returned_orders' => $result->returnedOrders,
                'raw_result' => $result->raw,
                'checked_by' => $actor->id,
            ]);

            $this->audit->append([
                'entity_type' => 'order',
                'entity_id' => $order->id,
                'action' => 'customer_risk_check',
                'new_value' => ['orderNumber' => $order->order_number, 'customerId' => $order->customer_id, 'riskLevel' => $result->riskLevel->value, 'riskCheckId' => $row->id],
                'actor_user_id' => $actor->id,
                'actor_type' => ActorType::USER,
            ]);

            return $row;
        });

        return $this->present($row->load('checker:id,user_identifier'), $order);
    }

    private function findOrder(string $orderNumber): Order
    {
        $order = Order::query()->with('customer')->where('order_number', Str::upper($orderNumber))->first();
        if ($order === null || $order->customer === null) {
            throw new NotFound('Order not found.');
        }

        return $order;
    }

    private function latestFor(string $customerId): ?CustomerRiskCheck
    {
        // Selects the display columns only: raw_result is never read by a general-purpose path (§7.6).
        return CustomerRiskCheck::query()
            ->select(['id', 'customer_id', 'phone_number', 'risk_score', 'risk_level', 'total_orders', 'successful_orders', 'returned_orders', 'checked_at', 'checked_by'])
            ->with('checker:id,user_identifier')
            ->where('customer_id', $customerId)
            ->orderByDesc('checked_at')
            ->orderByDesc('id')
            ->first();
    }

    private function isCheckable(Order $order): bool
    {
        return in_array($order->order_status, self::CHECKABLE, true);
    }

    private function spendBudget(string $customerId): void
    {
        $key = 'risk-check:customer:'.$customerId;
        $max = max(1, (int) RateLimits::cfg('risk-check', 'max', 3));
        $minutes = max(1, (int) RateLimits::cfg('risk-check', 'minutes', 15));

        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new RateLimited(
                'Too many checks for this customer. Please try again later.',
                [],
                ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))],
            );
        }
        RateLimiter::hit($key, $minutes * 60);
    }

    /** A failed check keeps only a sanitised reason: never the key, the URL or the request. */
    private function failure(RiskProviderException $e): RiskCheckResult
    {
        return new RiskCheckResult(RiskLevel::CHECK_FAILED, null, null, null, null, ['error' => $e->getMessage()] + $e->detail);
    }

    /**
     * RiskCheckResponse (spec 16). No raw_result, no provider key.
     *
     * @return array<string, mixed>
     */
    private function present(?CustomerRiskCheck $row, Order $order): array
    {
        $can = $this->isCheckable($order);
        $gate = ['canTriggerFreshCheck' => $can, 'triggerBlockedReason' => $can ? null : self::MSG_BLOCKED];

        if ($row === null) {
            return [
                'available' => false,
                'phoneNumber' => (string) $order->customer->phone_number,
                'riskLevel' => RiskLevel::UNKNOWN->value,
                'riskScore' => null,
                'totalOrders' => null,
                'successfulOrders' => null,
                'returnedOrders' => null,
                'successRatePercent' => null,
                'checkedAt' => null,
                'checkedByUserIdentifier' => null,
                ...$gate,
                'message' => self::MSG_NEVER_CHECKED,
            ];
        }

        return [
            'available' => true,
            'phoneNumber' => $row->phone_number,
            'riskLevel' => $row->risk_level->value,
            'riskScore' => $row->risk_score === null ? null : (float) $row->risk_score,
            'totalOrders' => $row->total_orders,
            'successfulOrders' => $row->successful_orders,
            'returnedOrders' => $row->returned_orders,
            // Derived for display, never stored (§7.5).
            'successRatePercent' => $row->total_orders !== null && $row->successful_orders !== null && $row->total_orders > 0
                ? (int) round($row->successful_orders / $row->total_orders * 100) : null,
            'checkedAt' => $row->checked_at->utc()->toIso8601String(),
            'checkedByUserIdentifier' => $row->checker?->user_identifier,
            ...$gate,
            'message' => match (true) {
                $row->risk_level === RiskLevel::CHECK_FAILED => self::MSG_CHECK_FAILED,
                $row->risk_level === RiskLevel::UNKNOWN => $row->total_orders === null ? self::MSG_NO_HISTORY : self::MSG_LEVEL_UNDETERMINED,
                default => null,
            },
        ];
    }
}
