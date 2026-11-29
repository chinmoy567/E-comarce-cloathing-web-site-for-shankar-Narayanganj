<?php

namespace App\Models;

use App\Enums\RiskLevel;
use Database\Factories\CustomerRiskCheckFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One risk-check result for a customer (spec 16). Append-only history; order_id
 * is provenance only.
 */
class CustomerRiskCheck extends Model
{
    /** @use HasFactory<CustomerRiskCheckFactory> */
    use HasFactory, HasUuids;

    protected $table = 'customer_risk_checks';

    public const CREATED_AT = 'checked_at';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'risk_score' => 'decimal:2',
            'risk_level' => RiskLevel::class,
            'raw_result' => 'array',
            'checked_at' => 'immutable_datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }
}
