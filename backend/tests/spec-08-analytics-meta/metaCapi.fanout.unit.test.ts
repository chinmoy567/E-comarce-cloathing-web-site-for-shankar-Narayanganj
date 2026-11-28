/**
 * Meta pixel manager — CAPI fan-out to admin-saved pixels (spec 18 extension).
 * Every enabled pixel gets the event with its OWN token and the SAME event_id; one pixel failing
 * never blocks another; an undecryptable token is recorded FAILED without a request; Purchase is
 * claimed per pixel; tokens never appear in logs. safeFetch and repositories are stubbed.
 */

import { randomBytes } from 'node:crypto';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { applyTestEnv } from '../helpers/testEnv.ts';

applyTestEnv();

const KEY = randomBytes(32).toString('base64');

const safeFetch = vi.fn();
const createMetaEventLog = vi.fn(async () => undefined);
const updateMetaEventLogOutcome = vi.fn(async () => undefined);
const claimPurchaseLog = vi.fn();
const countAll = vi.fn();
const listEnabledForSend = vi.fn();
const loggerError = vi.fn();

vi.mock('../../src/lib/safeFetch.js', () => ({ safeFetch }));
vi.mock('../../src/lib/transaction.js', () => ({ withTransaction: async (fn: (c: unknown) => unknown) => fn({}) }));
vi.mock('../../src/lib/logger.js', () => ({ logger: { error: loggerError, warn: vi.fn(), info: vi.fn(), debug: vi.fn() } }));
vi.mock('../../src/repositories/analytics.repository.js', () => ({ createMetaEventLog, updateMetaEventLogOutcome, claimPurchaseLog }));
vi.mock('../../src/repositories/metaPixels.repository.js', () => ({ countAll, listEnabledForSend }));

const { sendMetaCapiEvent } = await import('../../src/services/analytics/metaCapi.js');
const { invalidateMetaPixelCache, aadFor } = await import('../../src/services/analytics/metaPixelTargets.js');
const { resetEnvCache } = await import('../../src/config/env.js');
const { encryptSecret, parseKey } = await import('../../src/lib/secretBox.js');

const EVENT_ID = '22222222-2222-4222-8222-222222222222';
const payload = {
  event_name: 'AddToCart',
  event_id: EVENT_ID,
  event_time: 1_700_000_000,
  event_source_url: 'https://frabrilike.com/product/x',
} as never;

const TOKEN_A = 'TOKEN-AAAA-secret';
const TOKEN_B = 'TOKEN-BBBB-secret';

function row(id: string, pixelId: string, token: string, testEventCode: string | null = null) {
  return { id, pixelId, ciphertext: encryptSecret(token, parseKey(KEY), aadFor(id)), testEventCode };
}

type Call = [string, { body: string }];
const calls = () => safeFetch.mock.calls as unknown as Call[];
const bodyFor = (pixelId: string) => JSON.parse(calls().find(([u]) => u.includes(`/${pixelId}/events`))![1].body);

beforeEach(() => {
  vi.clearAllMocks();
  process.env.META_PIXEL_ID = '999999999';
  process.env.META_CAPI_ACCESS_TOKEN = 'ENV-TOKEN-secret';
  process.env.META_TOKEN_ENCRYPTION_KEY = KEY;
  delete process.env.META_TEST_EVENT_CODE;
  delete process.env.META_GRAPH_API_VERSION;
  resetEnvCache();
  invalidateMetaPixelCache();
  countAll.mockResolvedValue(2);
  listEnabledForSend.mockResolvedValue([row('a', '111111111', TOKEN_A, 'TESTA1'), row('b', '222222222', TOKEN_B)]);
  claimPurchaseLog.mockImplementation(async (_db: unknown, i: { pixel_id: string }) => `log-${i.pixel_id}`);
});

describe('sendMetaCapiEvent fan-out', () => {
  it('sends to every enabled pixel with its own token and one shared event_id; the env pixel is not used', async () => {
    safeFetch.mockResolvedValue({ ok: true, status: 200 });
    await sendMetaCapiEvent(payload, {}, {});

    expect(safeFetch).toHaveBeenCalledTimes(2);
    expect(calls().some(([u]) => u.includes('999999999'))).toBe(false);
    const a = bodyFor('111111111');
    const b = bodyFor('222222222');
    expect(a.access_token).toBe(TOKEN_A);
    expect(b.access_token).toBe(TOKEN_B);
    expect(a.data[0].event_id).toBe(EVENT_ID);
    expect(b.data[0].event_id).toBe(EVENT_ID);
    // test_event_code is per pixel
    expect(a.test_event_code).toBe('TESTA1');
    expect('test_event_code' in b).toBe(false);
    expect(createMetaEventLog).toHaveBeenCalledWith({}, expect.objectContaining({ pixel_id: '111111111', status: 'SENT' }));
    expect(createMetaEventLog).toHaveBeenCalledWith({}, expect.objectContaining({ pixel_id: '222222222', status: 'SENT' }));
  });

  it('isolates failures: one pixel rejecting or throwing does not stop the other', async () => {
    safeFetch.mockImplementation(async (url: string) => {
      if (url.includes('111111111')) throw new Error(`network down ${TOKEN_A}`);
      return { ok: true, status: 200 };
    });
    await expect(sendMetaCapiEvent(payload, {}, {})).resolves.toBeUndefined();

    expect(safeFetch).toHaveBeenCalledTimes(2);
    expect(createMetaEventLog).toHaveBeenCalledWith({}, expect.objectContaining({ pixel_id: '111111111', status: 'FAILED' }));
    expect(createMetaEventLog).toHaveBeenCalledWith({}, expect.objectContaining({ pixel_id: '222222222', status: 'SENT' }));
  });

  it('never writes a token to logs or the event log, even when an error message contains it', async () => {
    safeFetch.mockImplementation(async (url: string) =>
      url.includes('111111111')
        ? { ok: false, status: 400, text: async () => `bad token ${TOKEN_A}` }
        : Promise.reject(new Error(`boom ${TOKEN_B}`)),
    );
    await sendMetaCapiEvent(payload, {}, {});

    const logged = JSON.stringify([loggerError.mock.calls, createMetaEventLog.mock.calls]);
    expect(logged).not.toContain(TOKEN_A);
    expect(logged).not.toContain(TOKEN_B);
    expect(logged).toContain('[redacted]');
  });

  it('records FAILED with no request for a pixel whose token cannot be decrypted', async () => {
    const bad = { ...row('c', '333333333', 'x'), id: 'moved-row' }; // aad mismatch
    listEnabledForSend.mockResolvedValue([bad, row('b', '222222222', TOKEN_B)]);
    safeFetch.mockResolvedValue({ ok: true, status: 200 });
    await sendMetaCapiEvent(payload, {}, {});

    expect(safeFetch).toHaveBeenCalledTimes(1);
    expect(createMetaEventLog).toHaveBeenCalledWith({}, expect.objectContaining({ pixel_id: '333333333', status: 'FAILED' }));
  });

  it('records FAILED for saved pixels when the encryption key is missing', async () => {
    delete process.env.META_TOKEN_ENCRYPTION_KEY;
    resetEnvCache();
    invalidateMetaPixelCache();
    await sendMetaCapiEvent(payload, {}, {});
    expect(safeFetch).not.toHaveBeenCalled();
    expect(createMetaEventLog).toHaveBeenCalledTimes(2);
    expect(createMetaEventLog).toHaveBeenCalledWith({}, expect.objectContaining({ status: 'FAILED' }));
  });

  it('sends nowhere (SKIPPED) when pixels are saved but all are disabled — no env fallback', async () => {
    countAll.mockResolvedValue(1);
    listEnabledForSend.mockResolvedValue([]);
    await sendMetaCapiEvent(payload, {}, {});
    expect(safeFetch).not.toHaveBeenCalled();
    expect(createMetaEventLog).toHaveBeenCalledWith({}, expect.objectContaining({ status: 'SKIPPED', pixel_id: null }));
  });

  it('falls back to the env pixel when no pixel is saved', async () => {
    countAll.mockResolvedValue(0);
    safeFetch.mockResolvedValue({ ok: true, status: 200 });
    await sendMetaCapiEvent(payload, {}, {});
    expect(safeFetch).toHaveBeenCalledTimes(1);
    expect(bodyFor('999999999').access_token).toBe('ENV-TOKEN-secret');
  });

  it('never throws when the destination list cannot be read (database down)', async () => {
    countAll.mockRejectedValue(new Error('db down'));
    await expect(sendMetaCapiEvent(payload, {}, {})).resolves.toBeUndefined();
    expect(safeFetch).not.toHaveBeenCalled();
  });

  it('Purchase: claims a slot per pixel and skips only the pixel that already has it', async () => {
    claimPurchaseLog.mockImplementation(async (_db: unknown, i: { pixel_id: string }) =>
      i.pixel_id === '111111111' ? null : `log-${i.pixel_id}`,
    );
    safeFetch.mockResolvedValue({ ok: true, status: 200 });
    await sendMetaCapiEvent({ ...(payload as object), event_name: 'Purchase' } as never, {}, { orderId: 'order-1', exactlyOnce: true });

    expect(claimPurchaseLog).toHaveBeenCalledTimes(2);
    expect(safeFetch).toHaveBeenCalledTimes(1);
    expect(calls()[0]![0]).toContain('/222222222/');
    expect(updateMetaEventLogOutcome).toHaveBeenCalledWith({}, 'log-222222222', expect.objectContaining({ status: 'SENT' }));
    expect(createMetaEventLog).not.toHaveBeenCalled();
  });

  it('Purchase with no destination still claims its slot and records SKIPPED', async () => {
    countAll.mockResolvedValue(0);
    delete process.env.META_PIXEL_ID;
    resetEnvCache();
    invalidateMetaPixelCache();
    claimPurchaseLog.mockResolvedValue('log-none');
    await sendMetaCapiEvent({ ...(payload as object), event_name: 'Purchase' } as never, {}, { orderId: 'order-1', exactlyOnce: true });
    expect(claimPurchaseLog).toHaveBeenCalledWith({}, expect.objectContaining({ pixel_id: null }));
    expect(updateMetaEventLogOutcome).toHaveBeenCalledWith({}, 'log-none', expect.objectContaining({ status: 'SKIPPED' }));
  });
});
