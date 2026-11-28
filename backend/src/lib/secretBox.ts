import { createCipheriv, createDecipheriv, randomBytes } from 'node:crypto';

/**
 * Authenticated encryption for secrets stored at rest (11-security-hardening §11.9), e.g. a
 * Meta CAPI access token saved from the admin portal.
 *
 * AES-256-GCM with a random 96-bit IV per value. `aad` binds a ciphertext to the row it belongs
 * to, so a ciphertext copied into another row fails authentication instead of decrypting.
 * Output format: `v1:<iv>:<tag>:<ciphertext>` (base64 parts). The key is 32 bytes, supplied
 * base64-encoded from the backend environment, and never leaves the backend.
 *
 * Errors never include the plaintext, the key, or the ciphertext.
 */
const VERSION = 'v1';
const IV_BYTES = 12;
const TAG_BYTES = 16;

export class SecretBoxError extends Error {
  constructor(message: string) {
    super(message);
    this.name = 'SecretBoxError';
  }
}

/** Decodes a base64 key and checks it is exactly 32 bytes. */
export function parseKey(base64Key: string | undefined): Buffer {
  if (!base64Key) throw new SecretBoxError('Encryption key is not configured.');
  const key = Buffer.from(base64Key, 'base64');
  if (key.length !== 32) throw new SecretBoxError('Encryption key must be 32 bytes (base64-encoded).');
  return key;
}

export function encryptSecret(plaintext: string, key: Buffer, aad: string): string {
  const iv = randomBytes(IV_BYTES);
  const cipher = createCipheriv('aes-256-gcm', key, iv, { authTagLength: TAG_BYTES });
  cipher.setAAD(Buffer.from(aad, 'utf8'));
  const ciphertext = Buffer.concat([cipher.update(plaintext, 'utf8'), cipher.final()]);
  const tag = cipher.getAuthTag();
  return [VERSION, iv.toString('base64'), tag.toString('base64'), ciphertext.toString('base64')].join(':');
}

export function decryptSecret(sealed: string, key: Buffer, aad: string): string {
  const [version, ivB64, tagB64, ctB64, ...extra] = sealed.split(':');
  if (version !== VERSION || ivB64 === undefined || tagB64 === undefined || ctB64 === undefined || extra.length) {
    throw new SecretBoxError('Unsupported ciphertext format.');
  }
  const iv = Buffer.from(ivB64, 'base64');
  const tag = Buffer.from(tagB64, 'base64');
  if (iv.length !== IV_BYTES || tag.length !== TAG_BYTES) throw new SecretBoxError('Malformed ciphertext.');
  try {
    const decipher = createDecipheriv('aes-256-gcm', key, iv, { authTagLength: TAG_BYTES });
    decipher.setAAD(Buffer.from(aad, 'utf8'));
    decipher.setAuthTag(tag);
    return Buffer.concat([decipher.update(Buffer.from(ctB64, 'base64')), decipher.final()]).toString('utf8');
  } catch {
    // Wrong key, wrong row (aad) or tampered data — indistinguishable by design.
    throw new SecretBoxError('Ciphertext could not be authenticated.');
  }
}
