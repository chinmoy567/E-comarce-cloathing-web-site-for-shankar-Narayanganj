import { MetaEventPayload } from '@shared/analytics';
import type pg from 'pg';
import { getEnv } from '../../config/env.js';
import { logger } from '../../lib/logger.js';
import { safeFetch } from '../../lib/safeFetch.js';
import {
  claimPurchaseLog,
  createMetaEventLog,
  updateMetaEventLogOutcome,
} from '../../repositories/analytics.repository.js';
import { withTransaction } from '../../lib/transaction.js';
import { MetaUserData } from './metaUserData.js';
import { resolveCapiTargets, type CapiTarget } from './metaPixelTargets.js';

/**
 * Meta retires Graph API versions about two years after release (v18.0 expired 2026-01-26).
 * Override with META_GRAPH_API_VERSION so a version bump is configuration, not code.
 * Re-verified against Meta's Graph API changelog on 2026-11-28: v27.0 is the latest, and
 * v26.0 (introduced 2026-07-29) has no expiry date set yet.
 */
export const DEFAULT_GRAPH_API_VERSION = 'v26.0';

export type CapiOutcome = { status: 'SENT' | 'FAILED' | 'SKIPPED'; httpStatus?: number; errorMessage?: string };

type SendCtx = {
  orderId?: string;
  valueAmount?: number | null;
  /**
   * Purchase only: claim the (order, pixel) slot before each send, so every pixel receives a
   * given order's Purchase at most once (08-analytics-meta §6.3).
   */
  exactlyOnce?: boolean;
};

/**
 * Sends one event to every configured destination (enabled admin pixels, or the env pixel
 * when none are saved), each with its own token. Never throws to its caller: all failures are
 * caught, logged and recorded per pixel (§6.8). One pixel failing never blocks another — the
 * sends run independently. There is no retry: a timeout may mean Meta accepted the event, so a
 * blind retry risks double-counting. The event_id is identical for every pixel, so each pixel
 * still deduplicates its browser copy against this server copy (§6.4).
 */
export async function sendMetaCapiEvent(payload: MetaEventPayload, user: MetaUserData, ctx: SendCtx): Promise<void> {
  const valueAmount = ctx.valueAmount ?? payload.value ?? null;
  const base = { eventId: payload.event_id, eventName: payload.event_name, orderId: ctx.orderId, valueAmount };

  let targets: CapiTarget[];
  try {
    targets = await resolveCapiTargets();
  } catch (err) {
    // The destination list itself is unreadable (e.g. database down); nothing can be sent or logged.
    logger.error(
      { event_id: payload.event_id, error: err instanceof Error ? err.message : String(err) },
      'meta capi destinations unavailable',
    );
    return;
  }

  if (targets.length === 0) {
    await recordOutcome({ ...base, pixelId: null, exactlyOnce: ctx.exactlyOnce }, { status: 'SKIPPED' });
    return;
  }

  await Promise.allSettled(
    targets.map(async (target) => {
      const logId = ctx.exactlyOnce && ctx.orderId ? await claimSlot({ ...base, pixelId: target.pixelId }) : undefined;
      if (logId === null) return; // this pixel already has this order's Purchase

      const outcome =
        'error' in target
          ? ({ status: 'FAILED', errorMessage: target.error } satisfies CapiOutcome)
          : await postToMeta(target, payload, user);
      await recordOutcome({ ...base, pixelId: target.pixelId, logId }, outcome);
    }),
  );
}

/** One HTTP call to one pixel. Never throws. Exported for the admin "Send test event" action. */
export async function postToMeta(
  target: { pixelId: string; accessToken: string; testEventCode?: string },
  payload: MetaEventPayload,
  user: MetaUserData,
): Promise<CapiOutcome> {
  const env = getEnv();
  const graphApiVersion = env.META_GRAPH_API_VERSION || DEFAULT_GRAPH_API_VERSION;
  const endpoint = `https://graph.facebook.com/${graphApiVersion}/${target.pixelId}/events`;

  // Meta's documented CAPI call takes `access_token` as a request parameter;
  // it goes in the POST body (not the URL) so it never lands in access logs.
  const body = JSON.stringify({
    access_token: target.accessToken,
    data: [
      {
        event_name: payload.event_name,
        event_id: payload.event_id,
        event_time: payload.event_time,
        // Required by the Conversions API for every server event; every event here originates on the website.
        action_source: 'website',
        event_source_url: payload.event_source_url,
        user_data: user,
        custom_data: {
          value: payload.value,
          currency: payload.currency,
          content_name: payload.content_name,
          content_category: payload.content_category,
          content_type: payload.content_type,
          contents: payload.contents,
          content_ids: payload.content_ids,
          num_items: payload.num_items,
          search_string: payload.search_string,
        },
      },
    ],
    // Top-level beside `data`, per Meta's "Using the API" docs. Sent only when configured;
    // it must be absent in production so events count normally.
    ...(target.testEventCode ? { test_event_code: target.testEventCode } : {}),
  });

  try {
    const response = await safeFetch(endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body,
      allowedHosts: ['graph.facebook.com'],
      timeoutMs: 3000,
      maxResponseBytes: 1024 * 100, // 100 KB
    });

    if (response.ok) return { status: 'SENT', httpStatus: response.status };

    const errorMsg = redact((await response.text()).substring(0, 500), target.accessToken);
    logger.error(
      { event_id: payload.event_id, event_name: payload.event_name, pixel_id: target.pixelId, status: response.status, error: errorMsg },
      'meta capi request failed',
    );
    return { status: 'FAILED', httpStatus: response.status, errorMessage: errorMsg };
  } catch (err) {
    const errorMsg = redact((err instanceof Error ? err.message : String(err)).substring(0, 500), target.accessToken);
    logger.error(
      { event_id: payload.event_id, event_name: payload.event_name, pixel_id: target.pixelId, error: errorMsg },
      'meta capi send error',
    );
    return { status: 'FAILED', errorMessage: errorMsg };
  }
}

/** Defence in depth: a provider or network error string must never carry the token onward. */
function redact(text: string, token: string): string {
  return token ? text.split(token).join('[redacted]') : text;
}

type LogBase = {
  eventId: string;
  eventName: string;
  orderId?: string;
  valueAmount: number | null;
  pixelId: string | null;
};

/** Claims the Purchase slot for one pixel. Returns the row id, or null when already taken. */
async function claimSlot(input: LogBase): Promise<string | null | undefined> {
  try {
    return await withTransaction((db: pg.PoolClient) =>
      claimPurchaseLog(db, {
        event_id: input.eventId,
        order_id: input.orderId!,
        value_amount: input.valueAmount,
        pixel_id: input.pixelId,
      }),
    );
  } catch (err) {
    logger.error(
      { event_id: input.eventId, pixel_id: input.pixelId, error: err instanceof Error ? err.message : String(err) },
      'failed to claim meta purchase slot',
    );
    return null; // cannot prove exactly-once, so do not send
  }
}

async function recordOutcome(
  input: LogBase & { logId?: string; exactlyOnce?: boolean },
  outcome: CapiOutcome,
): Promise<void> {
  try {
    let logId = input.logId;
    if (!logId && input.exactlyOnce && input.orderId) {
      // Purchase with no destination: still claim the slot, so purchaseEventId shows and a
      // later emission cannot slip through.
      logId = (await claimSlot(input)) ?? undefined;
      if (!logId) return;
    }
    await withTransaction(async (db: pg.PoolClient) => {
      if (logId) {
        await updateMetaEventLogOutcome(db, logId, {
          status: outcome.status,
          http_status: outcome.httpStatus ?? null,
          error_message: outcome.errorMessage ?? null,
        });
        return;
      }
      await createMetaEventLog(db, {
        event_id: input.eventId,
        event_name: input.eventName,
        order_id: input.orderId,
        pixel_id: input.pixelId,
        channel: 'CAPI',
        status: outcome.status,
        http_status: outcome.httpStatus ?? null,
        error_message: outcome.errorMessage ?? null,
        value_amount: input.valueAmount,
      });
    });
  } catch (err) {
    logger.error(
      { event_id: input.eventId, pixel_id: input.pixelId, error: err instanceof Error ? err.message : String(err) },
      'failed to record meta event log',
    );
  }
}
