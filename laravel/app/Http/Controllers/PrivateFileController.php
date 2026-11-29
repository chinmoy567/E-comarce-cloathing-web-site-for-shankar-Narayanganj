<?php

namespace App\Http\Controllers;

use App\Enums\StorageVisibility;
use App\Exceptions\NotFound;
use App\Models\StorageObject;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams a private file (spec 06). Reached only through a signed, expiring link made by
 * StorageService::temporaryUrl() after a permission check; the `signed` middleware on the
 * route rejects anything else with 403. Never cached and never sniffed.
 */
final class PrivateFileController extends Controller
{
    public function __invoke(string $objectId): Response
    {
        $object = StorageObject::query()->whereKey($objectId)->whereNull('deleted_at')->first();
        if ($object === null || $object->visibility !== StorageVisibility::PRIVATE || $object->bucket !== 'private') {
            throw new NotFound;
        }

        $disk = Storage::disk('private');
        if (! $disk->exists($object->object_path)) {
            throw new NotFound;
        }

        return $disk->response($object->object_path, $object->id.'.webp', [
            'Content-Type' => $object->mime_type,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
