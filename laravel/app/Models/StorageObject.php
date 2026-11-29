<?php

namespace App\Models;

use App\Enums\StorageVisibility;
use Database\Factories\StorageObjectFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The registry row of one stored file (spec 06). bucket holds the Laravel disk
 * name. deleted_at is set when the file is removed from the disk.
 */
class StorageObject extends Model
{
    /** @use HasFactory<StorageObjectFactory> */
    use HasFactory, HasUuids;

    protected $table = 'storage_objects';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'visibility' => StorageVisibility::class,
            'deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
