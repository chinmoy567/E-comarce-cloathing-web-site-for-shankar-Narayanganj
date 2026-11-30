<?php

namespace App\Services\Cms;

use App\Models\User;
use App\Services\Storage\StorageService;
use App\Support\SiteUrl;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * CMS imagery (13-homepage-cms §13.11): the existing storage pipeline (content sniffing, re-encoding, public
 * disk), no second storage integration. The returned URL is absolute on the canonical origin.
 */
final class HomepageImageService
{
    public const KINDS = ['section-desktop', 'section-mobile', 'campaign-hero'];

    public function __construct(private readonly StorageService $storage) {}

    /** @return array{url: string} */
    public function upload(User $actor, UploadedFile $file, string $kind): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Unknown image kind.');
        }

        $object = $this->storage->storeImage($file, 'public', $kind === 'campaign-hero' ? 'campaign' : 'homepage_section', null, $actor->id);

        return ['url' => SiteUrl::absolute($this->storage->publicUrl($object))];
    }
}
