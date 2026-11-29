<?php

namespace App\Support;

use App\Exceptions\ValidationFailed;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Content-based upload check (11-security-hardening §11.6, spec 04). Used by the
 * image pipeline (spec 06) and payment screenshots (spec 11).
 *
 * The real type is read from the file's bytes (finfo), never from the client's header or
 * filename. It must be in the caller's allowlist, and the extension and the declared
 * Content-Type must agree with it. SVG and HTML are never allowlisted (stored XSS).
 */
final class UploadValidator
{
    /** Types that may never be accepted, even if a caller lists them. */
    private const FORBIDDEN = ['image/svg+xml', 'text/html', 'application/xhtml+xml', 'text/xml', 'application/xml', 'application/javascript', 'text/javascript'];

    private const EXTENSIONS = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
        'image/gif' => ['gif'],
        'application/pdf' => ['pdf'],
    ];

    /**
     * @param  list<string>  $allowedMimeTypes  for example ['image/jpeg', 'image/png', 'image/webp']
     * @return array{mime: string, extension: string, size: int}
     *
     * @throws ValidationFailed
     */
    public static function validate(UploadedFile $file, array $allowedMimeTypes, int $maxBytes): array
    {
        if (! $file->isValid()) {
            throw self::fail('The file could not be uploaded.');
        }

        $size = (int) $file->getSize();
        if ($size <= 0 || $size > $maxBytes) {
            throw self::fail('The file is empty or larger than the allowed size.');
        }

        $allowed = array_values(array_diff($allowedMimeTypes, self::FORBIDDEN));
        $mime = self::sniff($file);
        if ($mime === null || ! in_array($mime, $allowed, true)) {
            throw self::fail('This file type is not allowed.');
        }

        $extension = Str::lower($file->getClientOriginalExtension());
        if (! in_array($extension, self::EXTENSIONS[$mime] ?? [], true)) {
            throw self::fail('The file extension does not match its content.');
        }

        $declared = Str::lower((string) $file->getClientMimeType());
        if ($declared !== '' && $declared !== 'application/octet-stream' && $declared !== $mime) {
            throw self::fail('The file type does not match its content.');
        }

        return ['mime' => $mime, 'extension' => self::EXTENSIONS[$mime][0], 'size' => $size];
    }

    /** A fresh storage name; the caller's filename is never used as a path. */
    public static function storageName(string $extension): string
    {
        return Str::uuid()->toString().'.'.$extension;
    }

    private static function sniff(UploadedFile $file): ?string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file->getRealPath());

        return is_string($mime) && $mime !== '' ? Str::lower($mime) : null;
    }

    private static function fail(string $message): ValidationFailed
    {
        return new ValidationFailed($message, [['field' => 'file', 'message' => $message]]);
    }
}
