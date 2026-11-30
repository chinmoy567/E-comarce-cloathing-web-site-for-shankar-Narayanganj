<?php

namespace App\Services\Coupons;

use App\Enums\ActorType;
use App\Enums\CouponStatus;
use App\Enums\DiscountType;
use App\Exceptions\Conflict;
use App\Exceptions\NotFound;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Coupon management and the transaction-safe usage record (spec 10, 10-coupon §8.2-§8.9, §8.25).
 * Every change is audited with the previous and new values.
 */
final class CouponService
{
    /** The fields an admin edits; also what the audit log records. */
    private const EDITABLE = [
        'code', 'name', 'description', 'discount_type', 'discount_value', 'minimum_order_amount', 'maximum_discount_amount',
        'starts_at', 'expires_at', 'usage_limit', 'per_customer_limit', 'customer_eligibility',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    // ---- reading ---------------------------------------------------------------------------

    /**
     * @param  array{q?: ?string, status?: ?string, discount_type?: ?string}  $filters
     *                                                                                  status is a display status: ACTIVE, SCHEDULED, EXPIRED, DRAFT, DISABLED or ARCHIVED. Archived
     *                                                                                  coupons are left out unless that filter is chosen (§8.9).
     */
    public function paginate(array $filters, int $pageSize, int $page, ?CarbonImmutable $now = null): LengthAwarePaginator
    {
        $now ??= CarbonImmutable::now();
        $status = $filters['status'] ?? null;

        $query = Coupon::query()->with('creator:id,user_identifier')
            ->when($status === 'ARCHIVED', fn ($q) => $q->where('is_archived', true), fn ($q) => $q->where('is_archived', false))
            ->when($status === 'DRAFT', fn ($q) => $q->where('status', CouponStatus::DRAFT->value))
            ->when($status === 'DISABLED', fn ($q) => $q->where('status', CouponStatus::DISABLED->value))
            ->when($status === 'ACTIVE', fn ($q) => $q->where('status', CouponStatus::ACTIVE->value)->where('starts_at', '<=', $now)->where('expires_at', '>=', $now))
            ->when($status === 'SCHEDULED', fn ($q) => $q->where('status', CouponStatus::ACTIVE->value)->where('starts_at', '>', $now))
            ->when($status === 'EXPIRED', fn ($q) => $q->where('status', CouponStatus::ACTIVE->value)->where('expires_at', '<', $now))
            ->when($filters['discount_type'] ?? null, fn ($q, $type) => $q->where('discount_type', $type))
            ->when($filters['q'] ?? null, function ($q, $term) {
                $like = '%'.addcslashes($term, '\\%_').'%';
                $q->where(fn ($w) => $w->where('code', 'like', $like)->orWhere('name', 'like', $like));
            });

        return $query->orderByDesc('created_at')->orderByDesc('id')->paginate($pageSize, ['*'], 'page', $page);
    }

    public function find(string $id): Coupon
    {
        return Coupon::query()->with(['creator:id,user_identifier', 'updater:id,user_identifier'])->find($id)
            ?? throw new NotFound('Coupon not found.');
    }

    /** The number of different customers who used the coupon: an aggregate only (§8.30). */
    public function distinctCustomers(string $couponId): int
    {
        return (int) CouponUsage::query()->where('coupon_id', $couponId)->distinct()->count('customer_id');
    }

    public function usages(string $couponId, int $pageSize, int $page): LengthAwarePaginator
    {
        return CouponUsage::query()->where('coupon_id', $couponId)->with('order:id,order_number')
            ->orderByDesc('used_at')->orderByDesc('id')->paginate($pageSize, ['*'], 'page', $page);
    }

    // ---- writing ---------------------------------------------------------------------------

    /**
     * New coupons start as DRAFT: going live is a separate permission (coupon.status).
     *
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): Coupon
    {
        $data = $this->prepare($data);

        return DB::transaction(function () use ($actor, $data) {
            try {
                $coupon = Coupon::query()->create($data + [
                    'status' => CouponStatus::DRAFT,
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw Conflict::withCode('COUPON_CODE_EXISTS', 'A coupon with this code already exists.');
            }
            $this->record($actor, $coupon->id, 'coupon_created', null, $this->snapshot($coupon->refresh()));

            return $coupon;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(User $actor, string $id, array $data): Coupon
    {
        $data = $this->prepare($data);

        return DB::transaction(function () use ($actor, $id, $data) {
            $coupon = $this->lock($id);
            if ($coupon->is_archived) {
                throw Conflict::withCode('COUPON_ARCHIVED', 'An archived coupon cannot be edited.');
            }
            $before = $this->snapshot($coupon);

            try {
                $coupon->fill($data)->forceFill(['updated_by' => $actor->id])->save();
            } catch (UniqueConstraintViolationException) {
                throw Conflict::withCode('COUPON_CODE_EXISTS', 'A coupon with this code already exists.');
            }
            $this->record($actor, $id, 'coupon_updated', $before, $this->snapshot($coupon->refresh()));

            return $coupon;
        });
    }

    /** Activate or deactivate. A coupon never goes back to DRAFT, and an archived one stays archived. */
    public function setStatus(User $actor, string $id, CouponStatus $status): Coupon
    {
        if ($status === CouponStatus::DRAFT) {
            throw Conflict::withCode('COUPON_STATUS_INVALID', 'A coupon cannot be moved back to draft.');
        }

        return DB::transaction(function () use ($actor, $id, $status) {
            $coupon = $this->lock($id);
            if ($coupon->is_archived) {
                throw Conflict::withCode('COUPON_ARCHIVED', 'An archived coupon cannot be changed.');
            }
            if ($coupon->status === $status) {
                return $coupon;
            }
            $previous = $coupon->status->value;
            $coupon->forceFill(['status' => $status, 'updated_by' => $actor->id])->save();
            $this->record($actor, $id, 'coupon_status_changed', ['status' => $previous], ['status' => $status->value]);

            return $coupon;
        });
    }

    /**
     * 10-coupon §8.9: a never-used coupon is deleted; a used one is archived, because historical orders
     * refer to it. Returns 'deleted' or 'archived'.
     */
    public function deleteOrArchive(User $actor, string $id): string
    {
        return DB::transaction(function () use ($actor, $id) {
            $coupon = $this->lock($id);
            $before = $this->snapshot($coupon) + ['status' => $coupon->status->value];

            if (! CouponUsage::query()->where('coupon_id', $id)->exists()) {
                $coupon->delete();
                $this->record($actor, $id, 'coupon_deleted', $before, null);

                return 'deleted';
            }

            if (! $coupon->is_archived) {
                $coupon->forceFill(['is_archived' => true, 'updated_by' => $actor->id])->save();
                $this->record($actor, $id, 'coupon_archived', ['is_archived' => false], ['is_archived' => true]);
            }

            return 'archived';
        });
    }

    // ---- redemption (called by spec 11 only) -------------------------------------------------

    /**
     * Records one redemption (10-coupon §8.25). It must run inside the caller's order-creation transaction
     * and never opens its own, so the usage row, the counter and the order stand or fall together.
     *
     * The coupon row is locked first. Every concurrent redeemer of this coupon queues behind that lock, which
     * makes the per-customer count safe without gap-lock races. The conditional UPDATE is the ceiling itself:
     * zero rows affected means the limit was reached in this instant. On a failure nothing has been written.
     */
    public function recordCouponUsage(string $couponId, string $orderId, string $customerId, string $discountAmount, ?int $perCustomerLimit): UsageResult
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('recordCouponUsage() must run inside the order-creation transaction.');
        }

        DB::table('coupons')->where('id', $couponId)->lockForUpdate()->value('id') ?? throw new NotFound('Coupon not found.');

        if ($perCustomerLimit !== null) {
            $used = CouponUsage::query()->where('coupon_id', $couponId)->where('customer_id', $customerId)->count();
            if ($used >= $perCustomerLimit) {
                return UsageResult::failed(UsageResult::PER_CUSTOMER_LIMIT_REACHED);
            }
        }

        $affected = DB::update(
            'UPDATE coupons SET usage_count = usage_count + 1, updated_at = ? WHERE id = ? AND (usage_limit IS NULL OR usage_count < usage_limit)',
            [CarbonImmutable::now()->format('Y-m-d H:i:s.u'), $couponId],
        );
        if ($affected === 0) {
            return UsageResult::failed(UsageResult::USAGE_LIMIT_REACHED);
        }

        CouponUsage::query()->create([
            'coupon_id' => $couponId,
            'order_id' => $orderId,
            'customer_id' => $customerId,
            'discount_amount' => $discountAmount,
        ]);

        return UsageResult::ok();
    }

    // ---- helpers ---------------------------------------------------------------------------

    /** Only the editable fields, with the code normalized (§8.4a) and a fixed-amount maximum dropped. */
    private function prepare(array $data): array
    {
        $data = array_intersect_key($data, array_flip(self::EDITABLE));
        $data['code'] = CouponValidator::normalize((string) $data['code']);
        if (($data['discount_type'] ?? null) === DiscountType::FIXED_AMOUNT->value) {
            $data['maximum_discount_amount'] = null; // the CHECK constraint forbids one (§8.4b)
        }

        return $data;
    }

    private function lock(string $id): Coupon
    {
        return Coupon::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Coupon not found.');
    }

    /** @return array<string, mixed> */
    private function snapshot(Coupon $coupon): array
    {
        $out = [];
        foreach (self::EDITABLE as $field) {
            $value = $coupon->{$field};
            $out[$field] = $value instanceof \BackedEnum ? $value->value : ($value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value);
        }

        return $out;
    }

    private function record(User $actor, string $id, string $action, ?array $previous, ?array $new): void
    {
        $this->audit->append([
            'entity_type' => 'coupon',
            'entity_id' => $id,
            'action' => $action,
            'previous_value' => $previous,
            'new_value' => $new,
            'actor_user_id' => $actor->id,
            'actor_type' => ActorType::USER,
        ]);
    }
}
