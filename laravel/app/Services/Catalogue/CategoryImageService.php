<?php

namespace App\Services\Catalogue;

use App\Enums\ActorType;
use App\Exceptions\NotFound;
use App\Models\Category;
use App\Models\StorageObject;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Storage\StorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A category's single image (spec 06). Replacing writes a new file (new name), so a cached or
 * in-flight copy of the old one is never half-overwritten; the old file is removed afterwards.
 */
final class CategoryImageService
{
    public function __construct(
        private readonly StorageService $storage,
        private readonly AuditLogger $audit,
    ) {}

    public function upload(string $categoryId, UploadedFile $file, User $actor): Category
    {
        $this->category($categoryId);
        $stored = $this->storage->writeImage($file, 'public', 'category', $categoryId);

        try {
            $replaced = DB::transaction(function () use ($categoryId, $stored, $actor) {
                $category = Category::query()->whereKey($categoryId)->lockForUpdate()->first() ?? throw new NotFound('Category not found.');
                $old = $this->liveObjects($categoryId);

                $object = $this->storage->register($stored, $actor->id);
                $category->forceFill(['image_url' => $this->storage->publicUrl($object)])->save();
                $this->record($actor, $categoryId, 'category_image_uploaded', null, ['object_id' => $object->id]);

                return $old->filter(fn (StorageObject $o) => $o->id !== $object->id);
            });
        } catch (Throwable $e) {
            $this->storage->discard($stored);
            throw $e;
        }

        $this->removeQuietly($replaced);

        return $this->category($categoryId);
    }

    public function clear(string $categoryId, User $actor): Category
    {
        $this->category($categoryId);

        $old = DB::transaction(function () use ($categoryId, $actor) {
            $category = Category::query()->whereKey($categoryId)->lockForUpdate()->first() ?? throw new NotFound('Category not found.');
            $old = $this->liveObjects($categoryId);

            if ($category->image_url !== null || $old->isNotEmpty()) {
                $category->forceFill(['image_url' => null])->save();
                $this->record($actor, $categoryId, 'category_image_cleared', ['object_ids' => $old->pluck('id')->all()], null);
            }

            return $old;
        });

        $old->each(fn (StorageObject $o) => $this->storage->delete($o));

        return $this->category($categoryId);
    }

    private function liveObjects(string $categoryId)
    {
        return StorageObject::query()
            ->where('owner_entity_type', 'category')->where('owner_entity_id', $categoryId)
            ->whereNull('deleted_at')->get();
    }

    /** Old files are cleaned up after the new image is saved; a failure here must not undo the upload. */
    private function removeQuietly($objects): void
    {
        foreach ($objects as $object) {
            try {
                $this->storage->delete($object);
            } catch (Throwable) {
                Log::warning('An old category image could not be removed', ['object_id' => $object->id]);
            }
        }
    }

    private function category(string $id): Category
    {
        return Category::query()->find($id) ?? throw new NotFound('Category not found.');
    }

    private function record(User $actor, string $categoryId, string $action, ?array $previous, ?array $new): void
    {
        $this->audit->append([
            'entity_type' => 'category',
            'entity_id' => $categoryId,
            'action' => $action,
            'previous_value' => $previous,
            'new_value' => $new,
            'actor_user_id' => $actor->id,
            'actor_type' => ActorType::USER,
        ]);
    }
}
