<?php

namespace App\Services\Storage;

/** The result of ImagePipeline: normalized WebP bytes plus the optional extra sizes. */
final class ProcessedImage
{
    /**
     * @param  array<int, string>  $responsive  width => WebP bytes (only widths smaller than the image)
     */
    public function __construct(
        public readonly string $webp,
        public readonly int $width,
        public readonly int $height,
        public readonly array $responsive = [],
        public readonly ?string $jpeg = null,
    ) {}
}
