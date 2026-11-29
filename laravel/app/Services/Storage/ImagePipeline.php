<?php

namespace App\Services\Storage;

use App\Exceptions\ValidationFailed;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Re-encodes an uploaded image (11-security-hardening §11.6, spec 06): decode, apply the EXIF
 * orientation, cap the longest edge, write WebP. Re-encoding drops every byte that is not pixels
 * (EXIF/GPS, embedded scripts, polyglot tails), so what is stored is only what this class made.
 */
final class ImagePipeline
{
    /** Refuse decoding anything this large: GD would need gigabytes of memory. */
    private const MAX_SOURCE_PIXELS = 40_000_000;

    private readonly ImageManager $images;

    public function __construct()
    {
        $this->images = new ImageManager(new Driver);
    }

    /**
     * @param  bool  $variants  also produce the responsive WebP sizes and a JPEG copy (public images)
     *
     * @throws ValidationFailed INVALID_IMAGE when the bytes do not decode as an image
     */
    public function process(string $path, bool $variants): ProcessedImage
    {
        $this->assertDecodable($path);

        try {
            $max = (int) config('frabrilike.storage.max_dimension');
            $quality = (int) config('frabrilike.storage.webp_quality');

            $image = $this->images->read($path)->scaleDown($max, $max);
            $webp = $image->encode(new WebpEncoder($quality))->toString();
            $width = $image->width();
            $height = $image->height();

            $responsive = [];
            $jpeg = null;
            if ($variants) {
                foreach ((array) config('frabrilike.storage.responsive_widths') as $target) {
                    $target = (int) $target;
                    if ($target < $width) {
                        $responsive[$target] = $this->images->read($webp)->scaleDown(width: $target)->encode(new WebpEncoder($quality))->toString();
                    }
                }
                $jpeg = $this->images->read($webp)->encode(new JpegEncoder(85))->toString();
            }
        } catch (Throwable $e) {
            report($e);
            throw $this->invalid();
        }

        return new ProcessedImage($webp, $width, $height, $responsive, $jpeg);
    }

    private function assertDecodable(string $path): void
    {
        $info = @getimagesize($path);
        if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_SOURCE_PIXELS) {
            throw $this->invalid();
        }
    }

    private function invalid(): ValidationFailed
    {
        return ValidationFailed::withCode('INVALID_IMAGE', 'The image could not be read. Please upload a different file.', [
            ['field' => 'file', 'message' => 'The image could not be read.'],
        ]);
    }
}
