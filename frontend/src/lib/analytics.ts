'use client';

import { CURRENCY, META_EVENTS, MetaEventName, MetaEventPayload, newEventId } from '@shared/analytics';
import type { PurchaseContents } from '@/lib/account';

/**
 * Single client analytics module (08-analytics-meta §6.9): one call produces both the
 * Pixel copy and the CAPI copy with ONE event_id (§6.4). Purchase is never sent from a
 * click — the CAPI copy is server-initiated; see `firePixelPurchase` for the Pixel copy.
 *
 * Rules: never throws, never awaited, never retried (§6.8). The browser never computes a
 * value — callers may only pass a `value` copied verbatim from a backend response; the
 * backend recomputes its own copy from ids and quantities (§8.31).
 */
type FbqFunction = ((...args: unknown[]) => void) & {
  q?: unknown[];
  queue?: unknown[];
  loaded?: boolean;
  version?: string;
  callMethod?: (...args: unknown[]) => void;
  push?: unknown;
};
type FbqWindow = Window & { fbq?: FbqFunction; _fbq?: FbqFunction };

type ClientEventName = Exclude<MetaEventName, typeof META_EVENTS.PURCHASE>;

const MAX_CONTENT_IDS = 50;
const MAX_SEARCH_LENGTH = 200;

/**
 * Pixel loading state. While the enabled pixel IDs are being fetched ('loading'), Pixel calls are
 * held in a small bounded queue and replayed after `init`, so the first PageView is not lost.
 * 'off' means no pixel is configured: calls are dropped (the CAPI copy still goes to the backend).
 */
let pixelState: 'idle' | 'loading' | 'ready' | 'off' = 'idle';
const pendingPixelCalls: unknown[][] = [];
const MAX_PENDING_PIXEL_CALLS = 20;
const PIXEL_LOOKUP_TIMEOUT_MS = 4000;
const PIXEL_ID_PATTERN = /^[0-9]{5,20}$/;

function getFbq(): FbqFunction | undefined {
  return typeof window === 'undefined' ? undefined : (window as FbqWindow).fbq;
}

/** Calls the Pixel now, or queues the call while pixel IDs are still loading. */
function pixelCall(...args: unknown[]): void {
  const fbq = getFbq();
  if (typeof fbq === 'function') {
    fbq(...args);
    return;
  }
  if (pixelState === 'loading' && pendingPixelCalls.length < MAX_PENDING_PIXEL_CALLS) {
    pendingPixelCalls.push(args);
  }
}

/** Pixel parameters come from an allowlist, so a caller cannot leak an extra field. */
function pixelParams(payload: Partial<MetaEventPayload>): Record<string, unknown> {
  const params: Record<string, unknown> = {};
  if (payload.content_ids?.length) params.content_ids = payload.content_ids.slice(0, MAX_CONTENT_IDS);
  if (payload.contents?.length) params.contents = payload.contents;
  if (payload.content_name) params.content_name = payload.content_name;
  if (payload.content_category) params.content_category = payload.content_category;
  if (payload.search_string) params.search_string = payload.search_string.slice(0, MAX_SEARCH_LENGTH);
  if (payload.num_items) params.num_items = payload.num_items;
  if (payload.content_type) params.content_type = payload.content_type;
  if (typeof payload.value === 'number') {
    params.value = payload.value;
    params.currency = CURRENCY;
  }
  return params;
}

function readCookie(name: string): string | undefined {
  try {
    const match = document.cookie.split('; ').find((c) => c.startsWith(`${name}=`));
    return match ? decodeURIComponent(match.slice(name.length + 1)) : undefined;
  } catch {
    return undefined;
  }
}

export function track(eventName: ClientEventName, payload: Partial<MetaEventPayload> = {}): void {
  try {
    const eventId = newEventId();

    // Pixel copy (a no-op when the Pixel is not configured or is blocked).
    pixelCall('track', eventName, pixelParams(payload), { eventID: eventId });

    // CAPI copy with the same event_id. Fire-and-forget; no value is ever sent.
    void sendToBackend(eventName, eventId, payload);
  } catch {
    // Analytics must never break the user experience.
  }
}

/**
 * Pixel-only Purchase for the opportunistic browser copy (spec 18). Reuses the backend's
 * deterministic purchaseEventId, value and content fields verbatim, so this copy matches the
 * server-sent CAPI copy field for field and Meta deduplicates the pair (§6.4).
 * Never posts to the backend and is not reachable through `track()`.
 */
export function firePixelPurchase(input: {
  eventId: string;
  value: number;
  contents: PurchaseContents | null;
}): void {
  try {
    const params: Record<string, unknown> = { value: input.value, currency: CURRENCY, content_type: 'product' };
    if (input.contents) {
      params.content_ids = input.contents.content_ids.slice(0, MAX_CONTENT_IDS);
      params.contents = input.contents.contents.slice(0, MAX_CONTENT_IDS);
      params.num_items = input.contents.num_items;
    }
    pixelCall('track', META_EVENTS.PURCHASE, params, { eventID: input.eventId });
  } catch {
    // ignore
  }
}

async function sendToBackend(
  eventName: ClientEventName,
  eventId: string,
  payload: Partial<MetaEventPayload>,
): Promise<void> {
  try {
    // The Express API is a separate origin; the Next app has no /api proxy.
    const apiBase = process.env.NEXT_PUBLIC_API_BASE_URL?.replace(/\/$/, '');
    if (!apiBase) return;

    const contents = payload.contents?.slice(0, MAX_CONTENT_IDS).map((c) => ({ id: c.id, quantity: c.quantity }));
    const fbp = readCookie('_fbp');
    const fbc = readCookie('_fbc');

    await fetch(`${apiBase}/api/analytics/event`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      keepalive: true,
      body: JSON.stringify({
        eventName,
        eventId,
        eventSourceUrl: window.location.origin + window.location.pathname,
        payload: {
          contentIds: payload.content_ids?.slice(0, MAX_CONTENT_IDS),
          contents: contents?.length ? contents : undefined,
          searchString: payload.search_string?.slice(0, MAX_SEARCH_LENGTH),
        },
        fbp,
        fbc,
      }),
    });
  } catch {
    // Ignored: analytics failures are invisible to the customer (§6.8).
  }
}

/**
 * The Pixel IDs to load. Admin-managed pixels come from the backend (IDs only, never a token).
 * When the backend reports no managed pixels (`managed: false`) or cannot be reached, the
 * build-time NEXT_PUBLIC_META_PIXEL_ID is used. When pixels are managed but all are disabled,
 * nothing loads — matching the server, which then sends to no pixel either.
 */
async function resolvePixelIds(): Promise<string[]> {
  const envId = process.env.NEXT_PUBLIC_META_PIXEL_ID?.trim();
  const fallback = envId && PIXEL_ID_PATTERN.test(envId) ? [envId] : [];
  const apiBase = process.env.NEXT_PUBLIC_API_BASE_URL?.replace(/\/$/, '');
  if (!apiBase) return fallback;

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), PIXEL_LOOKUP_TIMEOUT_MS);
  try {
    // The response is HTTP-cached for 60 s by the backend's Cache-Control header.
    const res = await fetch(`${apiBase}/api/analytics/pixels`, { credentials: 'omit', signal: controller.signal });
    if (!res.ok) return fallback;
    const body = (await res.json()) as { data?: { pixelIds?: unknown; managed?: unknown } };
    if (body?.data?.managed !== true) return fallback;
    const ids = Array.isArray(body.data.pixelIds) ? body.data.pixelIds : [];
    return [...new Set(ids.filter((id): id is string => typeof id === 'string' && PIXEL_ID_PATTERN.test(id)))];
  } catch {
    return fallback;
  } finally {
    clearTimeout(timer);
  }
}

/** Standard Pixel stub plus one `init` per pixel; `track` then reports to every initialised pixel. */
function installPixel(pixelIds: string[]): void {
  const w = window as FbqWindow;
  const stub: FbqFunction = function (...args: unknown[]) {
    if (stub.callMethod) stub.callMethod(...args);
    else (stub.queue as unknown[]).push(args);
  } as FbqFunction;
  stub.push = stub;
  stub.loaded = true;
  stub.version = '2.0';
  stub.queue = [];
  w.fbq = stub;
  w._fbq = stub;

  for (const id of pixelIds) stub('init', id);

  const script = document.createElement('script');
  script.async = true;
  script.src = 'https://connect.facebook.net/en_US/fbevents.js';
  document.head.appendChild(script);
}

/**
 * Initialise the Meta Pixel for every enabled pixel. Idempotent: StrictMode, hot reload and
 * remounts never inject a second script or a second `init`.
 */
export function initPixel(): void {
  if (typeof window === 'undefined') return;
  if (pixelState !== 'idle' || (window as FbqWindow).fbq) return;
  pixelState = 'loading';

  void resolvePixelIds().then((ids) => {
    try {
      if (ids.length === 0) {
        pixelState = 'off';
        pendingPixelCalls.length = 0;
        return;
      }
      installPixel(ids);
      pixelState = 'ready';
      const queued = pendingPixelCalls.splice(0);
      for (const args of queued) pixelCall(...args);
    } catch {
      pixelState = 'off';
    }
  });
}
