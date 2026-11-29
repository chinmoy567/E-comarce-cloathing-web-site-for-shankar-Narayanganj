<?php

namespace App\Models;

use Database\Factories\EmailVerificationTokenFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A pending email change, confirmed by an emailed link (spec 08). Only the
 * token's SHA-256 is stored.
 */
class EmailVerificationToken extends Model
{
    /** @use HasFactory<EmailVerificationTokenFactory> */
    use HasFactory, HasUuids;

    protected $table = 'email_verification_tokens';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'consumed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
