import { randomBytes } from 'node:crypto';
import type { Express } from 'express';
import request from 'supertest';
import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { TEST_DATABASE_URL, dropSchema, resetSchema, scopedUrl } from '../helpers/schemaFixture.js';
import { applyTestEnv } from '../helpers/testEnv.js';
import { resetEnvCache } from '../../src/config/env.js';
import { loginAsAdmin, type AdminSession } from '../helpers/adminSession.js';

/**
 * Meta pixel manager over HTTP (spec 18 extension): Admin-only RBAC (system.configure), strict
 * validation, write-only token (never in any response, audit row or event log; ciphertext at
 * rest), keep-token-on-update, enable/disable, delete, audit trail, the public pixel-id endpoint,
 * and "Send test event" with Meta stubbed (no real network call).
 */
const SCHEMA = 'spec18_meta_pixels_api';
const PASSWORD = 'MetaPixelsApiTestPass12';
const TOKEN = `EAAG${'x'.repeat(60)}SECRET`;
const TOKEN_2 = `EAAG${'y'.repeat(60)}SECRET2`;

const safeFetch = vi.fn();
vi.mock('../../src/lib/safeFetch.js', () => ({ safeFetch }));

describe.skipIf(!TEST_DATABASE_URL)('admin Meta pixel manager API', () => {
  let app: Express;
  let withTransaction: typeof import('../../src/lib/transaction.js').withTransaction;
  let resetTransactionPool: typeof import('../../src/lib/transaction.js').resetTransactionPool;
  let admin: AdminSession;
  let manager: AdminSession;

  beforeAll(async () => {
    await resetSchema(SCHEMA);
    applyTestEnv();
    process.env.DATABASE_URL = scopedUrl(SCHEMA);
    process.env.RL_AUTHENTICATED_CEILING_MAX = '100000';
    process.env.META_TOKEN_ENCRYPTION_KEY = randomBytes(32).toString('base64');
    resetEnvCache();

    ({ withTransaction, resetTransactionPool } = await import('../../src/lib/transaction.js'));
    await resetTransactionPool();
    const usersRepository = await import('../../src/repositories/users.repository.js');
    const { hashPassword } = await import('../../src/lib/password.js');
    const { createApp } = await import('../../src/app.js');
    app = createApp();

    const passwordHash = await hashPassword(PASSWORD);
    await usersRepository.create({ role: 'ADMIN', userIdentifier: 'meta-admin', passwordHash, mustChangePassword: false });
    await usersRepository.create({ role: 'MANAGER', userIdentifier: 'meta-manager', passwordHash, mustChangePassword: false });
    admin = await loginAsAdmin(app, 'meta-admin', PASSWORD);
    manager = await loginAsAdmin(app, 'meta-manager', PASSWORD);
  }, 90_000);

  afterAll(async () => {
    await resetTransactionPool?.();
    await dropSchema(SCHEMA);
  });

  beforeEach(() => {
    safeFetch.mockReset();
  });

  const create = (body: Record<string, unknown>) => admin.post('/api/admin/meta-pixels').send(body);
  const valid = (over: Record<string, unknown> = {}) => ({
    label: 'Main store',
    pixelId: '4447139902205834',
    accessToken: TOKEN,
    testEventCode: 'TEST12345',
    ...over,
  });

  async function dbText(sql: string): Promise<string> {
    return withTransaction(async (c) => JSON.stringify((await c.query(sql)).rows));
  }

  it('401 without a session and 403 for a Manager on every route', async () => {
    const id = '00000000-0000-4000-8000-000000000000';
    const routes: Array<[string, string]> = [
      ['get', '/api/admin/meta-pixels'],
      ['post', '/api/admin/meta-pixels'],
      ['patch', `/api/admin/meta-pixels/${id}`],
      ['delete', `/api/admin/meta-pixels/${id}`],
      ['post', `/api/admin/meta-pixels/${id}/test-event`],
    ];
    for (const [method, url] of routes) {
      const anon = await (request(app) as unknown as Record<string, (u: string) => request.Test>)[method]!(url).send(valid());
      expect(anon.status, `${method} ${url} anon`).toBe(401);
      const m = method === 'get' ? manager.agent.get(url) : method === 'delete' ? manager.del(url) : (manager as unknown as Record<string, (u: string) => request.Test>)[method]!(url).send(valid());
      const res = await m;
      expect(res.status, `${method} ${url} manager`).toBe(403);
      expect(JSON.stringify(res.body)).not.toContain(TOKEN);
    }
    expect(await dbText('SELECT count(*) FROM meta_pixels')).toContain('"0"');
  });

  it('rejects invalid input with 400 and never echoes the token', async () => {
    const cases = [
      valid({ pixelId: 'abc123' }),
      valid({ pixelId: '123' }),
      valid({ label: '' }),
      valid({ label: 'x'.repeat(81) }),
      valid({ accessToken: 'short' }),
      valid({ accessToken: `${TOKEN} with spaces` }),
      valid({ testEventCode: 'bad code!' }),
      { ...valid(), extra: 'field' },
    ];
    for (const body of cases) {
      const res = await create(body);
      expect(res.status, JSON.stringify(body).slice(0, 60)).toBe(400);
      expect(JSON.stringify(res.body)).not.toContain(TOKEN);
    }
  });

  it('creates, lists, edits, disables, enables and deletes a pixel; the token is write-only throughout', async () => {
    const created = await create(valid());
    expect(created.status).toBe(201);
    expect(created.body.data).toMatchObject({ label: 'Main store', pixelId: '4447139902205834', tokenSet: true, isEnabled: true });
    expect(JSON.stringify(created.body)).not.toContain(TOKEN);
    expect(created.body.data).not.toHaveProperty('accessToken');
    const id = created.body.data.id as string;

    // Stored encrypted, never in plaintext.
    const stored = await dbText(`SELECT access_token_ciphertext FROM meta_pixels`);
    expect(stored).toContain('v1:');
    expect(stored).not.toContain(TOKEN);

    // Duplicate pixel id → 409.
    expect((await create(valid({ label: 'Dup' }))).status).toBe(409);

    const list = await admin.agent.get('/api/admin/meta-pixels');
    expect(list.status).toBe(200);
    expect(list.body.data.pixels).toHaveLength(1);
    expect(list.body.data.usingEnvFallback).toBe(false);
    expect(JSON.stringify(list.body)).not.toContain(TOKEN);

    // Edit without a token keeps the saved ciphertext unchanged.
    const before = await dbText(`SELECT access_token_ciphertext FROM meta_pixels`);
    const edited = await admin.patch(`/api/admin/meta-pixels/${id}`).send({ label: 'Renamed', testEventCode: '' });
    expect(edited.status).toBe(200);
    expect(edited.body.data).toMatchObject({ label: 'Renamed', testEventCode: null, tokenSet: true });
    expect(await dbText(`SELECT access_token_ciphertext FROM meta_pixels`)).toBe(before);

    // Replacing the token re-encrypts.
    const replaced = await admin.patch(`/api/admin/meta-pixels/${id}`).send({ accessToken: TOKEN_2 });
    expect(replaced.status).toBe(200);
    expect(JSON.stringify(replaced.body)).not.toContain(TOKEN_2);
    expect(await dbText(`SELECT access_token_ciphertext FROM meta_pixels`)).not.toBe(before);

    expect((await admin.patch(`/api/admin/meta-pixels/${id}`).send({ isEnabled: false })).body.data.isEnabled).toBe(false);
    expect((await request(app).get('/api/analytics/pixels')).body.data).toEqual({ pixelIds: [], managed: true });
    expect((await admin.patch(`/api/admin/meta-pixels/${id}`).send({ isEnabled: true })).body.data.isEnabled).toBe(true);
    const pub = await request(app).get('/api/analytics/pixels');
    expect(pub.body.data).toEqual({ pixelIds: ['4447139902205834'], managed: true });
    expect(JSON.stringify(pub.body)).not.toContain('SECRET');

    expect((await admin.patch(`/api/admin/meta-pixels/${id}`).send({})).status).toBe(400);

    expect((await admin.del(`/api/admin/meta-pixels/${id}`)).status).toBe(204);
    expect((await admin.del(`/api/admin/meta-pixels/${id}`)).status).toBe(404);
    expect((await admin.agent.get('/api/admin/meta-pixels')).body.data.usingEnvFallback).toBe(true);
    expect((await request(app).get('/api/analytics/pixels')).body.data).toEqual({ pixelIds: [], managed: false });

    // Every change was audited, and no audit row holds a token.
    const audit = await dbText(`SELECT action, previous_value, new_value FROM audit_logs WHERE entity_type = 'meta_pixel' ORDER BY created_at`);
    for (const action of ['meta_pixel_created', 'meta_pixel_updated', 'meta_pixel_disabled', 'meta_pixel_enabled', 'meta_pixel_deleted']) {
      expect(audit).toContain(action);
    }
    expect(audit).not.toContain(TOKEN);
    expect(audit).not.toContain(TOKEN_2);
    expect(audit).not.toContain('v1:');
  });

  it('"Send test event" posts one PageView to that pixel only, with its test code, and reports the outcome', async () => {
    const id = (await create(valid({ pixelId: '1111111111111111' }))).body.data.id as string;
    safeFetch.mockResolvedValue({ ok: true, status: 200 });

    const res = await admin.post(`/api/admin/meta-pixels/${id}/test-event`).send();
    expect(res.status).toBe(200);
    expect(res.body.data).toMatchObject({ status: 'SENT', httpStatus: 200, testEventCodeUsed: true });
    expect(JSON.stringify(res.body)).not.toContain(TOKEN);

    expect(safeFetch).toHaveBeenCalledTimes(1);
    const [url, opts] = safeFetch.mock.calls[0] as unknown as [string, { body: string }];
    expect(url).toContain('/1111111111111111/events');
    const body = JSON.parse(opts.body);
    expect(body.access_token).toBe(TOKEN);
    expect(body.test_event_code).toBe('TEST12345');
    expect(body.data[0].event_name).toBe('PageView');

    // Latest status shows on the list.
    const list = await admin.agent.get('/api/admin/meta-pixels');
    expect(list.body.data.pixels[0].lastEvent).toMatchObject({ status: 'SENT', eventName: 'PageView' });

    // A Meta error is reported, not thrown, and the token is redacted from the message.
    safeFetch.mockResolvedValue({ ok: false, status: 400, text: async () => `{"error":"Invalid token ${TOKEN}"}` });
    const failed = await admin.post(`/api/admin/meta-pixels/${id}/test-event`).send();
    expect(failed.status).toBe(200);
    expect(failed.body.data.status).toBe('FAILED');
    expect(JSON.stringify(failed.body)).not.toContain(TOKEN);
    expect(await dbText('SELECT error_message FROM meta_event_log')).not.toContain(TOKEN);
  });
});
