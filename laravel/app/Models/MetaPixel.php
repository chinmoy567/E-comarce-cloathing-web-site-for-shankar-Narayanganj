<?php

namespace App\Models;

use Database\Factories\MetaPixelFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Meta Pixel / Conversions API destination added from the admin portal
 * (spec 18). The access token is encrypted with APP_KEY and never serialized.
 */
class MetaPixel extends Model
{
    /** @use HasFactory<MetaPixelFactory> */
    use HasFactory, HasUuids;

    protected $table = 'meta_pixels';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected $hidden = ['access_token_ciphertext'];

    protected function casts(): array
    {
        return [
            'access_token_ciphertext' => 'encrypted',
            'is_enabled' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
