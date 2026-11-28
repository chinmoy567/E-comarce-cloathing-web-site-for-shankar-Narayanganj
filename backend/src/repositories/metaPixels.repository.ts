import { run, type Db } from './db.js';

/**
 * `meta_pixels` — admin-managed Meta Pixel / CAPI destinations (migration 0028).
 *
 * The ciphertext column is read by exactly one function, `listEnabledForSend`, which feeds the
 * CAPI sender. Every admin-facing read returns `MetaPixelRecord`, which has no token field at
 * all, so a token cannot reach a response by accident.
 */

export type MetaEventStatus = 'SENT' | 'FAILED' | 'SKIPPED';

export type MetaPixelRecord = {
  id: string;
  label: string;
  pixelId: string;
  testEventCode: string | null;
  isEnabled: boolean;
  createdBy: string | null;
  createdAt: Date;
  updatedAt: Date;
  lastEvent: {
    eventName: string;
    status: MetaEventStatus;
    httpStatus: number | null;
    errorMessage: string | null;
    sentAt: Date;
  } | null;
};

export type MetaPixelSendRow = {
  id: string;
  pixelId: string;
  ciphertext: string;
  testEventCode: string | null;
};

type Row = {
  id: string;
  label: string;
  pixel_id: string;
  test_event_code: string | null;
  is_enabled: boolean;
  created_by: string | null;
  created_at: Date;
  updated_at: Date;
  last_event_name: string | null;
  last_status: MetaEventStatus | null;
  last_http_status: number | null;
  last_error_message: string | null;
  last_sent_at: Date | null;
};

const SELECT_RECORD = `
  SELECT p.id, p.label, p.pixel_id, p.test_event_code, p.is_enabled, p.created_by, p.created_at, p.updated_at,
         l.event_name AS last_event_name, l.status AS last_status, l.http_status AS last_http_status,
         l.error_message AS last_error_message, l.sent_at AS last_sent_at
    FROM meta_pixels p
    LEFT JOIN LATERAL (
      SELECT event_name, status, http_status, error_message, sent_at
        FROM meta_event_log
       WHERE pixel_id = p.pixel_id
       ORDER BY sent_at DESC
       LIMIT 1
    ) l ON true`;

function toRecord(r: Row): MetaPixelRecord {
  return {
    id: r.id,
    label: r.label,
    pixelId: r.pixel_id,
    testEventCode: r.test_event_code,
    isEnabled: r.is_enabled,
    createdBy: r.created_by,
    createdAt: r.created_at,
    updatedAt: r.updated_at,
    lastEvent:
      r.last_status && r.last_sent_at
        ? {
            eventName: r.last_event_name ?? '',
            status: r.last_status,
            httpStatus: r.last_http_status,
            errorMessage: r.last_error_message,
            sentAt: r.last_sent_at,
          }
        : null,
  };
}

export async function listAll(db?: Db): Promise<MetaPixelRecord[]> {
  return run(db, async (c) => {
    const { rows } = await c.query<Row>(`${SELECT_RECORD} ORDER BY p.created_at ASC`);
    return rows.map(toRecord);
  });
}

export async function findById(id: string, db?: Db): Promise<MetaPixelRecord | null> {
  return run(db, async (c) => {
    const { rows } = await c.query<Row>(`${SELECT_RECORD} WHERE p.id = $1`, [id]);
    return rows[0] ? toRecord(rows[0]) : null;
  });
}

/** The ciphertext is needed to re-encrypt when nothing else changes; never returned to a client. */
export async function findCiphertextById(id: string, db?: Db): Promise<string | null> {
  return run(db, async (c) => {
    const { rows } = await c.query<{ access_token_ciphertext: string }>(
      'SELECT access_token_ciphertext FROM meta_pixels WHERE id = $1',
      [id],
    );
    return rows[0]?.access_token_ciphertext ?? null;
  });
}

export async function countAll(db?: Db): Promise<number> {
  return run(db, async (c) => {
    const { rows } = await c.query<{ n: string }>('SELECT count(*)::text AS n FROM meta_pixels');
    return Number(rows[0]?.n ?? 0);
  });
}

/** Sender-only read: enabled destinations with their encrypted token. */
export async function listEnabledForSend(db?: Db): Promise<MetaPixelSendRow[]> {
  return run(db, async (c) => {
    const { rows } = await c.query<{ id: string; pixel_id: string; access_token_ciphertext: string; test_event_code: string | null }>(
      'SELECT id, pixel_id, access_token_ciphertext, test_event_code FROM meta_pixels WHERE is_enabled ORDER BY created_at ASC',
    );
    return rows.map((r) => ({
      id: r.id,
      pixelId: r.pixel_id,
      ciphertext: r.access_token_ciphertext,
      testEventCode: r.test_event_code,
    }));
  });
}

/** Public Pixel IDs only — no token, no label. */
export async function listEnabledPixelIds(db?: Db): Promise<string[]> {
  return run(db, async (c) => {
    const { rows } = await c.query<{ pixel_id: string }>(
      'SELECT pixel_id FROM meta_pixels WHERE is_enabled ORDER BY created_at ASC',
    );
    return rows.map((r) => r.pixel_id);
  });
}

export async function insert(
  input: { id: string; label: string; pixelId: string; ciphertext: string; testEventCode: string | null; isEnabled: boolean; createdBy: string },
  db?: Db,
): Promise<void> {
  await run(db, (c) =>
    c.query(
      `INSERT INTO meta_pixels (id, label, pixel_id, access_token_ciphertext, test_event_code, is_enabled, created_by)
       VALUES ($1, $2, $3, $4, $5, $6, $7)`,
      [input.id, input.label, input.pixelId, input.ciphertext, input.testEventCode, input.isEnabled, input.createdBy],
    ),
  );
}

export async function update(
  id: string,
  input: { label: string; pixelId: string; ciphertext: string; testEventCode: string | null; isEnabled: boolean },
  db?: Db,
): Promise<boolean> {
  return run(db, async (c) => {
    const r = await c.query(
      `UPDATE meta_pixels
          SET label = $2, pixel_id = $3, access_token_ciphertext = $4, test_event_code = $5, is_enabled = $6, updated_at = now()
        WHERE id = $1`,
      [id, input.label, input.pixelId, input.ciphertext, input.testEventCode, input.isEnabled],
    );
    return (r.rowCount ?? 0) > 0;
  });
}

export async function remove(id: string, db?: Db): Promise<boolean> {
  return run(db, async (c) => {
    const r = await c.query('DELETE FROM meta_pixels WHERE id = $1', [id]);
    return (r.rowCount ?? 0) > 0;
  });
}
