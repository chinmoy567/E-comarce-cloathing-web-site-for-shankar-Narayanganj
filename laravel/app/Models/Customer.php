<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Enums\AreaUnitType;
use App\Enums\WardUnitType;
use App\Support\CustomerAddress;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A registered customer or a guest reference: the same kind of record, one row
 * per phone number, told apart by account_type (02-customer.md §2.9.4,
 * 05-admin-operations.md §5.7). Written only by CustomerService.
 */
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory, HasUuids;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'full_name', 'phone_number', 'email',
        'division', 'district', 'area_unit_type', 'area_unit_name',
        'ward_unit_type', 'ward_unit_name', 'detailed_address', 'postal_code',
    ];

    protected function casts(): array
    {
        return [
            'account_type' => AccountType::class,
            'area_unit_type' => AreaUnitType::class,
            'ward_unit_type' => WardUnitType::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'customer_id');
    }

    /** The login identity, for a registered customer only. */
    public function user(): HasOne
    {
        return $this->hasOne(User::class);
    }

    public function address(): CustomerAddress
    {
        return new CustomerAddress(
            $this->division,
            $this->district,
            $this->area_unit_type,
            $this->area_unit_name,
            $this->ward_unit_type,
            $this->ward_unit_name,
            $this->detailed_address,
            $this->postal_code,
        );
    }
}
