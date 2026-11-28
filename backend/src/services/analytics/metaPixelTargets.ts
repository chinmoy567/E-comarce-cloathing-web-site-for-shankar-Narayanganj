import { getEnv } from '../../config/env.js';
import { logger } from '../../lib/logger.js';
import { decryptSecret, parseKey } from '../../lib/secretBox.js';
import * as metaPixelsRepository from '../../repositories/metaPixels.repository.js';

/**
 * Where Meta events go. Every enabled `meta_pixels` row is a destination with its own token.
 * When the table holds no rows at all, the META_PIXEL_ID / META_CAPI_ACCESS_TOKEN env values are
 * the single destination, so an install that never used the admin page keeps working. Rows that
 * exist but are all disabled mean "send nowhere": the owner turned tracking off.
 *
 * Resolved destinations (decrypted tokens included) live only in this process's memory, for a
 * short TTL. Admin writes call `invalidateMetaPixelCache()` so a change applies on the next event.
 */

export type CapiTarget =
  | { pixelId: string; source: 'db' | 'env'; accessToken: string; testEventCode?: string }
  /** A saved row whose token cannot be decrypted (key changed or missing). Recorded as FAILED. */
  | { pixelId: string; source: 'db'; error: string };

const TTL_MS = 30_000;

let cached: { at: number; targets: CapiTarget[] } | null = null;

export function invalidateMetaPixelCache(): void {
  cached = null;
}

export function aadFor(rowId: string): string {
  return `meta_pixels:${rowId}`;
}

export async function resolveCapiTargets(now: number = Date.now()): Promise<CapiTarget[]> {
  if (cached && now - cached.at < TTL_MS) return cached.targets;

  const env = getEnv();
  const total = await metaPixelsRepository.countAll();
  let targets: CapiTarget[];

  if (total === 0) {
    targets =
      env.META_PIXEL_ID && env.META_CAPI_ACCESS_TOKEN
        ? [
            {
              pixelId: env.META_PIXEL_ID,
              source: 'env',
              accessToken: env.META_CAPI_ACCESS_TOKEN,
              testEventCode: env.META_TEST_EVENT_CODE,
            },
          ]
        : [];
  } else {
    const rows = await metaPixelsRepository.listEnabledForSend();
    let key: Buffer | null = null;
    let keyError: string | null = null;
    try {
      key = parseKey(env.META_TOKEN_ENCRYPTION_KEY);
    } catch (err) {
      keyError = err instanceof Error ? err.message : 'Encryption key unavailable.';
    }
    targets = rows.map((row): CapiTarget => {
      if (!key) return { pixelId: row.pixelId, source: 'db', error: keyError ?? 'Encryption key unavailable.' };
      try {
        return {
          pixelId: row.pixelId,
          source: 'db',
          accessToken: decryptSecret(row.ciphertext, key, aadFor(row.id)),
          testEventCode: row.testEventCode ?? undefined,
        };
      } catch {
        // Never log the ciphertext or key; the pixel id is enough to find the row.
        logger.error({ pixel_id: row.pixelId }, 'meta pixel token could not be decrypted');
        return { pixelId: row.pixelId, source: 'db', error: 'Saved token could not be decrypted. Re-enter the token.' };
      }
    });
  }

  cached = { at: now, targets };
  return targets;
}

/**
 * Pixel IDs for the storefront's browser Pixel. `managed` is true when the admin table is in use,
 * so the frontend knows not to fall back to its build-time NEXT_PUBLIC_META_PIXEL_ID.
 */
export async function listPublicPixelIds(): Promise<{ pixelIds: string[]; managed: boolean }> {
  const total = await metaPixelsRepository.countAll();
  if (total === 0) return { pixelIds: [], managed: false };
  return { pixelIds: await metaPixelsRepository.listEnabledPixelIds(), managed: true };
}
