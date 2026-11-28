/**
 * Meta pixel manager — at-rest token encryption (11-security-hardening §11.9).
 * AES-256-GCM round trip, row binding (aad), tamper and wrong-key detection,
 * and errors that never echo the secret.
 */

import { randomBytes } from 'node:crypto';
import { describe, expect, it } from 'vitest';
import { decryptSecret, encryptSecret, parseKey, SecretBoxError } from '../../src/lib/secretBox.js';

const key = randomBytes(32);
const TOKEN = 'EAAG-secret-token-value-1234567890';
const AAD = 'meta_pixels:11111111-1111-4111-8111-111111111111';

describe('secretBox', () => {
  it('round-trips a token and never stores it in plaintext', () => {
    const sealed = encryptSecret(TOKEN, key, AAD);
    expect(sealed.startsWith('v1:')).toBe(true);
    expect(sealed).not.toContain(TOKEN);
    expect(decryptSecret(sealed, key, AAD)).toBe(TOKEN);
  });

  it('uses a fresh IV, so the same token encrypts differently each time', () => {
    expect(encryptSecret(TOKEN, key, AAD)).not.toBe(encryptSecret(TOKEN, key, AAD));
  });

  it('rejects the wrong key', () => {
    const sealed = encryptSecret(TOKEN, key, AAD);
    expect(() => decryptSecret(sealed, randomBytes(32), AAD)).toThrow(SecretBoxError);
  });

  it('rejects a ciphertext moved to another row (aad mismatch)', () => {
    const sealed = encryptSecret(TOKEN, key, AAD);
    expect(() => decryptSecret(sealed, key, 'meta_pixels:other-row')).toThrow(SecretBoxError);
  });

  it('rejects tampered ciphertext', () => {
    const parts = encryptSecret(TOKEN, key, AAD).split(':');
    const ct = Buffer.from(parts[3]!, 'base64');
    ct[0] = ct[0]! ^ 0xff;
    parts[3] = ct.toString('base64');
    expect(() => decryptSecret(parts.join(':'), key, AAD)).toThrow(SecretBoxError);
  });

  it('rejects malformed input without echoing it', () => {
    try {
      decryptSecret(`v2:${TOKEN}`, key, AAD);
      throw new Error('expected a throw');
    } catch (err) {
      expect(err).toBeInstanceOf(SecretBoxError);
      expect((err as Error).message).not.toContain(TOKEN);
    }
  });

  it('parseKey requires exactly 32 base64 bytes', () => {
    expect(parseKey(key.toString('base64'))).toHaveLength(32);
    expect(() => parseKey(undefined)).toThrow(SecretBoxError);
    expect(() => parseKey(randomBytes(16).toString('base64'))).toThrow(SecretBoxError);
  });
});
