<?php

namespace App\Services\Storage;

/** A file already written to a disk but not yet registered in storage_objects. */
final class StoredImage
{
    /**
     * @param  list<string>  $paths  every path written (main file first, then sizes and the JPEG copy)
     */
    public function __construct(
        public readonly string $disk,
        public readonly string $path,
        public readonly array $paths,
        public readonly string $mime,
        public readonly int $bytes,
        public readonly int $width,
        public readonly int $height,
        public readonly string $checksum,
        public readonly ?string $ownerType,
        public readonly ?string $ownerId,
    ) {}
}
