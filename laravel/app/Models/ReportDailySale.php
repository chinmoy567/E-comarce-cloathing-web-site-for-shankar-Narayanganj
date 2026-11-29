<?php

namespace App\Models;

use Database\Factories\ReportDailySaleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One Asia/Dhaka day of the sales rollup (spec 20). Recomputed by
 * reports:refresh, never incremented.
 */
class ReportDailySale extends Model
{
    /** @use HasFactory<ReportDailySaleFactory> */
    use HasFactory;

    protected $table = 'report_daily_sales';

    protected $primaryKey = 'day';

    protected $keyType = 'string';

    public $incrementing = false;

    public const CREATED_AT = 'refreshed_at';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'day' => 'immutable_date',
            'gross_subtotal' => 'decimal:2',
            'total_discount' => 'decimal:2',
            'total_shipping' => 'decimal:2',
            'net_revenue' => 'decimal:2',
            'refreshed_at' => 'immutable_datetime',
        ];
    }
}
