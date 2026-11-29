<?php

namespace Database\Factories;

use App\Enums\StorageVisibility;
use App\Models\StorageObject;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<StorageObject> */
class StorageObjectFactory extends Factory
{
    protected $model = StorageObject::class;

    public function definition(): array
    {
        return [
            'bucket' => 'public',
            'object_path' => 'products/'.Str::uuid().'.webp',
            'visibility' => StorageVisibility::PUBLIC,
            'mime_type' => 'image/webp',
            'byte_size' => 1024,
            'width' => 800,
            'height' => 800,
            'checksum_sha256' => hash('sha256', Str::random(32)),
        ];
    }

    public function private(): static
    {
        return $this->state([
            'bucket' => 'private',
            'object_path' => 'payment-proofs/'.Str::uuid().'.webp',
            'visibility' => StorageVisibility::PRIVATE,
        ]);
    }
}
