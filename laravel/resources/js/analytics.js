/*
 * Meta analytics (spec 18, 08-analytics-meta 6.4 and 6.9): the one module that makes browser analytics calls.
 *
 * track() sends ONE event to both channels with ONE event_id: the Pixel copy (fbq) and the Conversions API copy
 * (POST /api/analytics/event, which the server queues). Event names come only from window.FRABRILIKE_META.events, which
 * the layout generates from the PHP MetaEvent enum. The browser never computes a monetary value and never sends one to
 * the server; it never sends an email, phone, name, token, Transaction ID or screenshot (the server hashes what it needs).
 * Nothing here is awaited, shows UI, throws, or retries (6.8). Purchase is never fired from a click: only the
 * server-driven copy, plus firePurchasePixel() for an order the server reports as confirmed.
 */

// The only keys that reach fbq(); anything else a caller passes is dropped.
const PIXEL_KEYS = ['content_ids', 'contents', 'content_name', 'content_category', 'search_string', 'num_items', 'content_type', 'value', 'currency'];
const FIRED_KEY = 'frabrilike.purchasePixelFired';

function meta() {
    return window.FRABRILIKE_META || null;
}

function newEventId() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    const hex = () => Math.floor(Math.random() * 16).toString(16);
    return 'xxxxxxxx-xxxx-4xxx-8xxx-xxxxxxxxxxxx'.replace(/x/g, hex);
}

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

/** Pixel parameters built from an allowlist. `value` and `currency` appear only when a server-supplied figure was passed. */
function pixelParams(payload) {
    const raw = {
        content_ids: payload.contentIds,
        contents: payload.contents ? payload.contents.map((c) => ({ id: c.id, quantity: c.quantity })) : undefined,
        content_name: payload.contentName,
        search_string: payload.searchString,
        num_items: payload.contents ? payload.contents.reduce((n, c) => n + c.quantity, 0) : undefined,
        content_type: payload.contentIds || payload.contents ? 'product' : undefined,
        value: payload.value !== undefined ? Number(payload.value) : undefined,
        currency: payload.value !== undefined ? meta().currency : undefined,
    };
    const params = {};
    PIXEL_KEYS.forEach((key) => {
        if (raw[key] !== undefined && raw[key] !== null) params[key] = raw[key];
    });
    return params;
}

/** The server copy carries ids, integer quantities and the search text only: no value (the route rejects one). */
function serverBody(eventName, eventId, payload) {
    const body = {};
    if (Array.isArray(payload.contentIds)) body.contentIds = payload.contentIds.slice(0, 50).map(String);
    if (Array.isArray(payload.contents)) body.contents = payload.contents.slice(0, 50).map((c) => ({ id: String(c.id), quantity: parseInt(c.quantity, 10) || 1 }));
    if (typeof payload.searchString === 'string' && payload.searchString !== '') body.searchString = payload.searchString.slice(0, 200);
    return { eventName, eventId, eventSourceUrl: window.location.href, payload: body };
}

/**
 * Reports one event to both channels. Returns nothing; callers never await it.
 * `payload`: { contentIds, contents: [{ id, quantity }], searchString, contentName, value, currency } (all optional).
 */
export function track(eventName, payload = {}) {
    try {
        const m = meta();
        if (!m || !Object.values(m.events).includes(eventName) || eventName === m.events.PURCHASE) return;
        const eventId = newEventId();

        try {
            if (typeof window.fbq === 'function') window.fbq('track', eventName, pixelParams(payload), { eventID: eventId });
        } catch {
            /* a blocked or broken Pixel never affects the page */
        }

        fetch('/api/analytics/event', {
            method: 'POST',
            keepalive: true,
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf() },
            body: JSON.stringify(serverBody(eventName, eventId, payload)),
        }).catch(() => {});
    } catch {
        /* analytics never throws */
    }
}

/** Fires the Pixel copy of Purchase once per event id in this browser, with the id the server used (6.4). */
function firePurchasePixel(eventId, params) {
    try {
        if (!meta() || typeof window.fbq !== 'function' || !eventId) return;
        let fired = [];
        try {
            fired = JSON.parse(window.localStorage.getItem(FIRED_KEY) || '[]');
        } catch {
            fired = [];
        }
        if (fired.includes(eventId)) return;
        window.fbq('track', meta().events.PURCHASE, params, { eventID: eventId });
        try {
            window.localStorage.setItem(FIRED_KEY, JSON.stringify(fired.concat(eventId).slice(-50)));
        } catch {
            /* private mode: the id may fire again on a later visit; Meta deduplicates on event_id */
        }
    } catch {
        /* never throws */
    }
}

function readJson(value) {
    try {
        return JSON.parse(value || '{}');
    } catch {
        return {};
    }
}

function onLoad() {
    const m = meta();
    if (!m) return; // not a storefront page (the back office never defines it)

    track(m.events.PAGE_VIEW);

    document.querySelectorAll('[data-track-event]').forEach((el) => {
        track(el.dataset.trackEvent, readJson(el.dataset.trackPayload));
    });
    document.querySelectorAll('[data-purchase-pixel]').forEach((el) => {
        firePurchasePixel(el.dataset.purchasePixel, readJson(el.dataset.purchaseParams));
    });
}

window.trackEvent = track;

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', onLoad);
else onLoad();
