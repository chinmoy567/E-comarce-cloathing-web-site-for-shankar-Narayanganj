<?php

namespace App\Services\Catalogue;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Slug generation (spec 05, seo skill §2). Lower-case ASCII, words joined with "-", at most 80
 * characters. Slugs are stable: renaming never changes one. Collisions get -2, -3 ... and are
 * settled by the UNIQUE(slug) key, not by a read-then-insert, so two concurrent creates with the
 * same name cannot both take a slug.
 */
final class SlugService
{
    public const MAX_LENGTH = 80;

    private const MAX_ATTEMPTS = 10;

    public function generate(string $name): string
    {
        $slug = Str::slug(Str::ascii($name));
        $slug = rtrim(substr($slug, 0, self::MAX_LENGTH), '-');

        return $slug !== '' ? $slug : 'item';
    }

    /** The Nth candidate: my-product, my-product-2, my-product-3 ... */
    public function candidate(string $base, int $attempt): string
    {
        if ($attempt <= 1) {
            return $base;
        }
        $suffix = '-'.$attempt;

        return rtrim(substr($base, 0, self::MAX_LENGTH - strlen($suffix)), '-').$suffix;
    }

    /**
     * Run $insert(slug) with successive candidates until the slug key accepts one. $insert should
     * do its whole write in its own transaction, so a refused attempt leaves nothing behind.
     * A unique violation on any other key (for example a SKU) is not a slug clash and is re-thrown.
     *
     * @template T
     *
     * @param  Closure(string): T  $insert
     * @return T
     */
    public function withUniqueSlug(string $name, string $slugKey, Closure $insert): mixed
    {
        $base = $this->generate($name);

        for ($attempt = 1; ; $attempt++) {
            try {
                return $insert($this->candidate($base, $attempt));
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::MAX_ATTEMPTS || ! str_contains($e->getMessage(), $slugKey)) {
                    throw $e;
                }
            }
        }
    }
}
