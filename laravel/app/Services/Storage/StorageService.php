<?php

namespace App\Services\Storage;

use App\Enums\StorageVisibility;
use App\Exceptions\NotFound;
use App\Exceptions\PayloadTooLarge;
use App\Exceptions\Upstream;
use App\Exceptions\ValidationFailed;
use App\Models\StorageObject;
use App\Support\UploadValidator;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The only class that writes uploaded files (spec 06).
 *
 * Disks: `public` (product and CMS images, served at /storage) and `private` (payment
 * screenshots, never web-served). A stored path is always `<owner type>/<owner id>/<uuid>.webp`;
 * the client's filename is discarded, so it can never shape a path or a content type.
 *
 * The write happens first and the registry row second (a row pointing at a missing file is the
 * worse failure). Callers that add their own rows in a transaction use writeImage(), register()
 * and discard() so a failed insert deletes the file again.
 */
final class StorageService
{
    public const OWNER_TYPES = ['product', 'category', 'payment', 'homepage_section', 'campaign'];

    private const ALLOWED_MIME = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(private readonly ImagePipeline $pipeline) {}

    /** Validate, re-encode and write a file, then register it. For uploads that have no other rows to add. */
    public function storeImage(UploadedFile $file, string $disk, ?string $ownerType, ?string $ownerId, ?string $uploadedBy): StorageObject
    {
        $stored = $this->writeImage($file, $disk, $ownerType, $ownerId);

        try {
            return $this->register($stored, $uploadedBy);
        } catch (Throwable $e) {
            $this->discard($stored);
            throw $e;
        }
    }

    /**
     * Validate, re-encode and write the files. Nothing is registered yet.
     *
     * @throws ValidationFailed UNSUPPORTED_FILE_TYPE | INVALID_IMAGE
     * @throws PayloadTooLarge FILE_TOO_LARGE
     * @throws Upstream when the disk refuses the write
     */
    public function writeImage(UploadedFile $file, string $disk, ?string $ownerType, ?string $ownerId): StoredImage
    {
        $this->assertDisk($disk);
        if ($ownerType !== null && ! in_array($ownerType, self::OWNER_TYPES, true)) {
            throw new InvalidArgumentException('Unknown owner type.');
        }

        $this->assertWithinSize($file);
        try {
            UploadValidator::validate($file, self::ALLOWED_MIME, (int) config('frabrilike.storage.max_upload_bytes'));
        } catch (ValidationFailed $e) {
            throw ValidationFailed::withCode('UNSUPPORTED_FILE_TYPE', $e->getMessage(), $e->details());
        }

        $image = $this->pipeline->process((string) $file->getRealPath(), variants: $disk === 'public');

        $base = $this->directory($ownerType, $ownerId).'/'.Str::uuid()->toString();
        $files = [$base.'.webp' => $image->webp];
        foreach ($image->responsive as $width => $bytes) {
            $files["{$base}-{$width}.webp"] = $bytes;
        }
        if ($image->jpeg !== null) {
            $files["{$base}.jpg"] = $image->jpeg;
        }

        $written = [];
        foreach ($files as $path => $bytes) {
            if (! $this->disk($disk)->put($path, $bytes)) {
                $this->removeFiles($disk, $written);
                Log::error('Storage write failed', ['disk' => $disk, 'path' => $path]);
                throw new Upstream('The file could not be saved. Please try again.');
            }
            $written[] = $path;
        }

        return new StoredImage(
            $disk, $base.'.webp', $written, 'image/webp', strlen($image->webp),
            $image->width, $image->height, hash('sha256', $image->webp), $ownerType, $ownerId,
        );
    }

    public function register(StoredImage $stored, ?string $uploadedBy): StorageObject
    {
        return StorageObject::query()->create([
            'bucket' => $stored->disk,
            'object_path' => $stored->path,
            'visibility' => $stored->disk === 'public' ? StorageVisibility::PUBLIC : StorageVisibility::PRIVATE,
            'mime_type' => $stored->mime,
            'byte_size' => $stored->bytes,
            'width' => $stored->width,
            'height' => $stored->height,
            'checksum_sha256' => $stored->checksum,
            'uploaded_by' => $uploadedBy,
            'owner_entity_type' => $stored->ownerType,
            'owner_entity_id' => $stored->ownerId,
        ]);
    }

    /** Compensating delete: remove files that were written but never registered. Never throws. */
    public function discard(StoredImage $stored): void
    {
        try {
            $this->removeFiles($stored->disk, $stored->paths);
        } catch (Throwable) {
            Log::error('Could not remove an unregistered upload', ['disk' => $stored->disk, 'path' => $stored->path]);
        }
    }

    /**
     * Remove the file (and its sizes) and mark the registry row deleted. If the disk refuses, the row
     * is left untouched and the error surfaces, so the registry never says "gone" for a served file.
     *
     * @throws Upstream
     */
    public function delete(StorageObject $object): void
    {
        if ($object->deleted_at !== null) {
            return;
        }

        $disk = $object->bucket;
        $this->assertDisk($disk);
        $stem = pathinfo($object->object_path, PATHINFO_FILENAME);

        $paths = [$object->object_path];
        foreach ($this->disk($disk)->files(dirname($object->object_path)) as $file) {
            $name = basename($file);
            if ($file !== $object->object_path && (str_starts_with($name, $stem.'-') || $name === $stem.'.jpg')) {
                $paths[] = $file;
            }
        }

        if (! $this->disk($disk)->delete($paths)) {
            Log::error('Storage delete failed', ['disk' => $disk, 'path' => $object->object_path]);
            throw new Upstream('The file could not be removed. Please try again.');
        }

        $object->forceFill(['deleted_at' => now()])->save();
    }

    /** Delete every live file owned by an entity (a product or category being removed). */
    public function deleteOwnedBy(string $ownerType, string $ownerId): void
    {
        StorageObject::query()
            ->where('owner_entity_type', $ownerType)
            ->where('owner_entity_id', $ownerId)
            ->whereNull('deleted_at')
            ->get()
            ->each(fn (StorageObject $object) => $this->delete($object));
    }

    /** Same-origin URL of a public file (the web server serves /storage). */
    public function publicUrl(StorageObject $object): string
    {
        if ($object->visibility !== StorageVisibility::PUBLIC) {
            throw new InvalidArgumentException('Only public files have a public URL.');
        }

        return self::urlForPath($object->object_path);
    }

    public static function urlForPath(string $path): string
    {
        return '/storage/'.ltrim($path, '/');
    }

    /** srcset candidates: the sizes that were written (smaller than the image), plus the main file. */
    public function srcset(StorageObject $object): string
    {
        $parts = [];
        $stem = preg_replace('/\.webp$/', '', $object->object_path);
        foreach ((array) config('frabrilike.storage.responsive_widths') as $width) {
            if ((int) $width < (int) $object->width) {
                $parts[] = self::urlForPath("{$stem}-{$width}.webp").' '.(int) $width.'w';
            }
        }
        $parts[] = self::urlForPath($object->object_path).' '.(int) $object->width.'w';

        return implode(', ', $parts);
    }

    /** A short-lived signed link to a private file. The caller must already have checked permission. */
    public function temporaryUrl(StorageObject $object, ?int $ttlSeconds = null): string
    {
        if ($object->visibility !== StorageVisibility::PRIVATE || $object->deleted_at !== null) {
            throw new NotFound;
        }

        $ttl = $ttlSeconds ?? (int) config('frabrilike.storage.private_url_ttl_seconds');

        return URL::temporarySignedRoute('files.private', now()->addSeconds($ttl), ['objectId' => $object->id]);
    }

    private function assertWithinSize(UploadedFile $file): void
    {
        $tooLarge = PayloadTooLarge::withCode('FILE_TOO_LARGE', 'The file is too large. The limit is 5 MB.');

        // PHP refuses a file over upload_max_filesize before the app sees it.
        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw $tooLarge;
        }
        if ($file->isValid() && (int) $file->getSize() > (int) config('frabrilike.storage.max_upload_bytes')) {
            throw $tooLarge;
        }
    }

    private function directory(?string $ownerType, ?string $ownerId): string
    {
        $type = $ownerType ?? 'misc';
        $id = ($ownerId !== null && preg_match('/^[A-Za-z0-9-]{1,64}$/', $ownerId)) ? $ownerId : 'unassigned';

        return "{$type}/{$id}";
    }

    private function assertDisk(string $disk): void
    {
        if (! in_array($disk, ['public', 'private'], true)) {
            throw new InvalidArgumentException('Unknown storage disk.');
        }
    }

    /** @param list<string> $paths */
    private function removeFiles(string $disk, array $paths): void
    {
        if ($paths !== []) {
            $this->disk($disk)->delete($paths);
        }
    }

    private function disk(string $disk): Filesystem
    {
        return Storage::disk($disk);
    }
}
