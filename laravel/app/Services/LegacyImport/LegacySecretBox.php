<?php

namespace App\Services\LegacyImport;

/**
 * Reads the secrets the old Node backend sealed with AES-256-GCM (backend/src/lib/secretBox.ts).
 * Format: `v1:<iv>:<tag>:<ciphertext>`, base64 parts, 12-byte IV, 16-byte tag. The additional
 * authenticated data binds a value to its row (`meta_pixels:<row id>`). Error messages never
 * carry the key, the ciphertext or the plaintext.
 */
final class LegacySecretBox
{
    private string $key;

    public function __construct(?string $base64Key)
    {
        $key = $base64Key === null || $base64Key === '' ? false : base64_decode($base64Key, true);

        if ($key === false || strlen($key) !== 32) {
            throw new ImportException('META_TOKEN_ENCRYPTION_KEY must be the legacy key: 32 bytes, base64-encoded.');
        }

        $this->key = $key;
    }

    public function decrypt(string $sealed, string $aad): string
    {
        $parts = explode(':', $sealed);

        if (count($parts) !== 4 || $parts[0] !== 'v1') {
            throw new ImportException('A legacy secret has an unsupported format.');
        }

        $iv = base64_decode($parts[1], true);
        $tag = base64_decode($parts[2], true);
        $ciphertext = base64_decode($parts[3], true);

        if ($iv === false || $tag === false || $ciphertext === false || strlen($iv) !== 12 || strlen($tag) !== 16) {
            throw new ImportException('A legacy secret is malformed.');
        }

        $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag, $aad);

        if ($plain === false) {
            throw new ImportException('A legacy secret could not be authenticated (wrong key or wrong row).');
        }

        return $plain;
    }
}
