import { randomUUID } from 'node:crypto';
import { META_EVENTS, newEventId, type MetaEventPayload } from '@shared/analytics';
import { getEnv } from '../../config/env.js';
import { ConflictError, NotFoundError, ServiceUnavailableError } from '../../lib/errors.js';
import { decryptSecret, encryptSecret, parseKey, SecretBoxError } from '../../lib/secretBox.js';
import { withTransaction } from '../../lib/transaction.js';
import * as analyticsRepository from '../../repositories/analytics.repository.js';
import * as auditRepository from '../../repositories/audit.repository.js';
import * as metaPixelsRepository from '../../repositories/metaPixels.repository.js';
import type { MetaPixelRecord } from '../../repositories/metaPixels.repository.js';
import { postToMeta, type CapiOutcome } from './metaCapi.js';
import { aadFor, invalidateMetaPixelCache } from './metaPixelTargets.js';
import { buildMetaUserData } from './metaUserData.js';

/**
 * Admin management of Meta Pixel / CAPI destinations (`system.configure`, Admin only —
 * 06-rbac §5.18 "System Configuration": Manager No).
 *
 * The access token is write-only: it is encrypted before it reaches the database, and no view
 * returned from here carries it — only `tokenSet`. Every write runs in one transaction with its
 * `audit_logs` row (06-rbac §5.16, 11-security §11.7); audit values never contain the token.
 */

export type Actor = { userId: string; requestId?: string };

export type MetaPixelView = {
  id: string;
  label: string;
  pixelId: string;
  testEventCode: string | null;
  isEnabled: boolean;
  tokenSet: true;
  createdAt: string;
  updatedAt: string;
  lastEvent: {
    eventName: string;
    status: 'SENT' | 'FAILED' | 'SKIPPED';
    httpStatus: number | null;
    errorMessage: string | null;
    sentAt: string;
  } | null;
};

export type MetaPixelsOverview = {
  pixels: MetaPixelView[];
  /** True when no pixel is saved and the server's env pixel is the active fallback. */
  usingEnvFallback: boolean;
  envFallbackConfigured: boolean;
};

function toView(r: MetaPixelRecord): MetaPixelView {
  return {
    id: r.id,
    label: r.label,
    pixelId: r.pixelId,
    testEventCode: r.testEventCode,
    isEnabled: r.isEnabled,
    // Ciphertext is NOT NULL in the schema, so every saved row has a token.
    tokenSet: true,
    createdAt: r.createdAt.toISOString(),
    updatedAt: r.updatedAt.toISOString(),
    lastEvent: r.lastEvent ? { ...r.lastEvent, sentAt: r.lastEvent.sentAt.toISOString() } : null,
  };
}

/** Audit snapshot: everything about the row except the token. */
function snapshot(r: Pick<MetaPixelRecord, 'label' | 'pixelId' | 'testEventCode' | 'isEnabled'>) {
  return { label: r.label, pixelId: r.pixelId, testEventCode: r.testEventCode, isEnabled: r.isEnabled };
}

function encryptionKey(): Buffer {
  try {
    return parseKey(getEnv().META_TOKEN_ENCRYPTION_KEY);
  } catch {
    throw new ServiceUnavailableError(
      'Token storage is not configured on the server (META_TOKEN_ENCRYPTION_KEY). Ask your developer to set it.',
    );
  }
}

const PIXEL_ID_TAKEN = 'meta_pixels_pixel_id_key';

function mapUnique(err: unknown): never {
  const pg = err as { code?: string; constraint?: string };
  if (pg?.code === '23505' && pg.constraint === PIXEL_ID_TAKEN) {
    throw new ConflictError('This Pixel ID is already added.', [{ field: 'pixelId', message: 'Already added.' }], 'META_PIXEL_EXISTS');
  }
  throw err;
}

export async function listPixels(): Promise<MetaPixelsOverview> {
  const env = getEnv();
  const rows = await metaPixelsRepository.listAll();
  return {
    pixels: rows.map(toView),
    usingEnvFallback: rows.length === 0,
    envFallbackConfigured: Boolean(env.META_PIXEL_ID && env.META_CAPI_ACCESS_TOKEN),
  };
}

export async function createPixel(
  actor: Actor,
  input: { label: string; pixelId: string; accessToken: string; testEventCode?: string | null; isEnabled?: boolean },
): Promise<MetaPixelView> {
  const key = encryptionKey();
  const id = randomUUID();
  const record = {
    id,
    label: input.label,
    pixelId: input.pixelId,
    ciphertext: encryptSecret(input.accessToken, key, aadFor(id)),
    testEventCode: input.testEventCode ?? null,
    isEnabled: input.isEnabled ?? true,
    createdBy: actor.userId,
  };

  const created = await withTransaction(async (client) => {
    await metaPixelsRepository.insert(record, client).catch(mapUnique);
    await auditRepository.append(
      {
        entityType: 'meta_pixel',
        entityId: id,
        action: 'meta_pixel_created',
        newValue: { ...snapshot(record), tokenSet: true },
        actorUserId: actor.userId,
        actorType: 'USER',
        requestId: actor.requestId ?? null,
      },
      client,
    );
    return metaPixelsRepository.findById(id, client);
  });
  invalidateMetaPixelCache();
  return toView(created!);
}

export async function updatePixel(
  actor: Actor,
  id: string,
  input: { label?: string; pixelId?: string; accessToken?: string; testEventCode?: string | null; isEnabled?: boolean },
): Promise<MetaPixelView> {
  const updated = await withTransaction(async (client) => {
    const current = await metaPixelsRepository.findById(id, client);
    if (!current) throw new NotFoundError('Pixel not found.');

    let ciphertext: string;
    if (input.accessToken !== undefined) {
      ciphertext = encryptSecret(input.accessToken, encryptionKey(), aadFor(id));
    } else {
      // No new token: keep the saved one as-is (the aad is the row id, so it stays valid).
      ciphertext = (await metaPixelsRepository.findCiphertextById(id, client))!;
    }

    const next = {
      label: input.label ?? current.label,
      pixelId: input.pixelId ?? current.pixelId,
      testEventCode: input.testEventCode !== undefined ? input.testEventCode : current.testEventCode,
      isEnabled: input.isEnabled ?? current.isEnabled,
    };
    await metaPixelsRepository.update(id, { ...next, ciphertext }, client).catch(mapUnique);

    const action =
      input.isEnabled !== undefined && Object.keys(input).length === 1
        ? input.isEnabled
          ? 'meta_pixel_enabled'
          : 'meta_pixel_disabled'
        : 'meta_pixel_updated';
    await auditRepository.append(
      {
        entityType: 'meta_pixel',
        entityId: id,
        action,
        previousValue: snapshot(current),
        newValue: { ...snapshot(next), tokenReplaced: input.accessToken !== undefined },
        actorUserId: actor.userId,
        actorType: 'USER',
        requestId: actor.requestId ?? null,
      },
      client,
    );
    return metaPixelsRepository.findById(id, client);
  });
  invalidateMetaPixelCache();
  return toView(updated!);
}

export async function deletePixel(actor: Actor, id: string): Promise<void> {
  await withTransaction(async (client) => {
    const current = await metaPixelsRepository.findById(id, client);
    if (!current) throw new NotFoundError('Pixel not found.');
    await metaPixelsRepository.remove(id, client);
    await auditRepository.append(
      {
        entityType: 'meta_pixel',
        entityId: id,
        action: 'meta_pixel_deleted',
        previousValue: snapshot(current),
        actorUserId: actor.userId,
        actorType: 'USER',
        requestId: actor.requestId ?? null,
      },
      client,
    );
  });
  invalidateMetaPixelCache();
}

export type TestEventResult = CapiOutcome & { eventId: string; testEventCodeUsed: boolean };

/**
 * Sends one PageView to this pixel only, with its own token, and records the outcome. Works on
 * a disabled pixel too, so a token can be checked before it goes live. When the pixel has a test
 * event code the event appears in Events Manager → Test events and is not counted.
 */
export async function sendTestEvent(
  actor: Actor,
  id: string,
  client: { ip?: string; userAgent?: string },
): Promise<TestEventResult> {
  const record = await metaPixelsRepository.findById(id);
  if (!record) throw new NotFoundError('Pixel not found.');
  const ciphertext = await metaPixelsRepository.findCiphertextById(id);

  let accessToken: string;
  try {
    accessToken = decryptSecret(ciphertext!, encryptionKey(), aadFor(id));
  } catch (err) {
    if (!(err instanceof SecretBoxError)) throw err;
    throw new ServiceUnavailableError('The saved token could not be decrypted. Re-enter the token and save.');
  }

  const payload: MetaEventPayload = {
    event_name: META_EVENTS.PAGE_VIEW,
    event_id: newEventId(),
    event_time: Math.floor(Date.now() / 1000),
    event_source_url: getEnv().PUBLIC_SITE_URL,
  };
  // Meta requires customer information on website events; the admin's own IP and user agent are
  // the only data available here, and nothing else is sent.
  const user = buildMetaUserData({ ip: client.ip, userAgent: client.userAgent });

  const outcome = await postToMeta(
    { pixelId: record.pixelId, accessToken, testEventCode: record.testEventCode ?? undefined },
    payload,
    user,
  );

  await withTransaction(async (db) => {
    await analyticsRepository.createMetaEventLog(db, {
      event_id: payload.event_id,
      event_name: payload.event_name,
      pixel_id: record.pixelId,
      channel: 'CAPI',
      status: outcome.status,
      http_status: outcome.httpStatus ?? null,
      error_message: outcome.errorMessage ?? null,
    });
    await auditRepository.append(
      {
        entityType: 'meta_pixel',
        entityId: id,
        action: 'meta_pixel_test_event',
        newValue: { pixelId: record.pixelId, status: outcome.status, httpStatus: outcome.httpStatus ?? null },
        actorUserId: actor.userId,
        actorType: 'USER',
        requestId: actor.requestId ?? null,
      },
      db,
    );
  });

  return { ...outcome, eventId: payload.event_id, testEventCodeUsed: Boolean(record.testEventCode) };
}
