<?php

namespace Tests\Support;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Helpers for the image upload tests (spec 06). Use with `uses(ImageHelpers::class)`.
 * Disks are faked, so no test writes into storage/app.
 */
trait ImageHelpers
{
    protected function fakeDisks(): void
    {
        Storage::fake('public');
        Storage::fake('private');
    }

    /** Real JPEG bytes of the given size. */
    protected function jpegBytes(int $width = 800, int $height = 600): string
    {
        $im = imagecreatetruecolor($width, $height);
        imagefill($im, 0, 0, imagecolorallocate($im, 51, 102, 204));
        ob_start();
        imagejpeg($im);

        return (string) ob_get_clean();
    }

    protected function pngBytes(int $width = 100, int $height = 100): string
    {
        $im = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    /** The same JPEG with an EXIF block (a GPS-style note) inserted right after the SOI marker. */
    protected function jpegWithExif(string $note = 'secret-gps-note', int $width = 800, int $height = 600): string
    {
        $jpeg = $this->jpegBytes($width, $height);
        $payload = "Exif\0\0MM\0\x2A\0\0\0\x08\0\0\0\0\0\0".$note;
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

        return substr($jpeg, 0, 2).$app1.substr($jpeg, 2);
    }

    protected function upload(string $name, string $bytes, ?string $mime = null): UploadedFile
    {
        $mime ??= match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'html' => 'text/html',
            default => 'image/jpeg',
        };
        $path = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, $mime, null, true);
    }

    protected function jpegUpload(int $width = 800, int $height = 600, string $name = 'photo.jpg'): UploadedFile
    {
        return $this->upload($name, $this->jpegBytes($width, $height));
    }

    protected function newProduct(): Product
    {
        return Product::factory()->create();
    }

    protected function newCategory(): Category
    {
        return Category::factory()->create();
    }

    /** POST a product image as the given staff member; JSON answer. */
    protected function postImage(User $staff, Product|string $product, UploadedFile $file, array $extra = [])
    {
        $id = $product instanceof Product ? $product->id : $product;

        return $this->asStaff($staff)->withHeaders(['Accept' => 'application/json'])
            ->post(route('admin.catalogue.products.images.store', $id), ['file' => $file] + $extra);
    }

    /** Add n images through the real route; returns the image ids in order. */
    protected function addImages(User $staff, Product $product, int $n): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = $this->postImage($staff, $product, $this->jpegUpload(200 + $i, 200))->assertCreated()->json('data.id');
            $this->forgetGuards();
        }

        return $ids;
    }

    /** @return list<array{id: string, is_primary: bool, display_order: int}> */
    protected function imageRows(Product|string $product): array
    {
        $id = $product instanceof Product ? $product->id : $product;

        return ProductImage::query()->where('product_id', $id)->orderBy('display_order')->get(['id', 'is_primary', 'display_order'])
            ->map(fn ($r) => ['id' => $r->id, 'is_primary' => (bool) $r->is_primary, 'display_order' => (int) $r->display_order])->all();
    }

    /** Every file currently on a faked disk. */
    protected function diskFiles(string $disk = 'public'): array
    {
        return Storage::disk($disk)->allFiles();
    }

    /** Ask for a signed link to a private file as the given staff member (JSON). */
    protected function issueUrl(User $who, string $objectId)
    {
        return $this->asStaff($who)->withHeaders(['Accept' => 'application/json'])->get(route('admin.storage.private.url', $objectId));
    }
}
