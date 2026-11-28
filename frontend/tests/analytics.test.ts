import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

type Win = { fbq?: ReturnType<typeof vi.fn>; location: { origin: string; pathname: string } };

let win: Win;
const firstCall = () => (win.fbq!.mock.calls[0] ?? []) as unknown[];
const fetchMock = vi.fn(async () => ({ ok: true }));

beforeEach(() => {
  vi.resetModules();
  fetchMock.mockClear();
  win = { fbq: vi.fn(), location: { origin: 'https://frabrilike.com', pathname: '/products/x' } };
  vi.stubGlobal('window', win);
  vi.stubGlobal('document', { cookie: '_fbp=fb.1.123.456; _fbc=fb.1.123.abc', createElement: vi.fn(() => ({})), head: { appendChild: vi.fn() } });
  vi.stubGlobal('fetch', fetchMock);
  process.env.NEXT_PUBLIC_API_BASE_URL = 'https://api.example.test';
});

afterEach(() => {
  vi.unstubAllGlobals();
  delete process.env.NEXT_PUBLIC_META_PIXEL_ID;
});

describe('track()', () => {
  it('uses the same event_id for the Pixel and the backend copy (§6.4)', async () => {
    const { track } = await import('../src/lib/analytics');
    track('ViewContent', { content_ids: ['p1'] });
    const pixelId = (firstCall()[3] as { eventID: string }).eventID;
    const body = JSON.parse((fetchMock.mock.calls[0] as unknown as [string, { body: string }])[1].body);
    expect(body.eventId).toBe(pixelId);
    expect(body.eventName).toBe('ViewContent');
  });

  it('never posts a value or price to the backend, and forwards fbp/fbc', async () => {
    const { track } = await import('../src/lib/analytics');
    track('AddToCart', { contents: [{ id: 'v1', quantity: 2, item_price: 500 }], value: 1000 });
    const body = JSON.parse((fetchMock.mock.calls[0] as unknown as [string, { body: string }])[1].body);
    expect(JSON.stringify(body)).not.toMatch(/value|item_price|1000|500/);
    expect(body.payload.contents).toEqual([{ id: 'v1', quantity: 2 }]);
    expect(body.fbp).toBe('fb.1.123.456');
    expect(body.fbc).toBe('fb.1.123.abc');
  });

  it('drops params outside the allowlist from the Pixel call', async () => {
    const { track } = await import('../src/lib/analytics');
    track('Search', { search_string: 'shirt', event_source_url: 'x' } as never);
    const params = firstCall()[2] as Record<string, unknown>;
    expect(params).toEqual({ search_string: 'shirt' });
  });

  it('never throws when the backend call fails', async () => {
    fetchMock.mockRejectedValueOnce(new Error('network'));
    const { track } = await import('../src/lib/analytics');
    expect(() => track('PageView', {})).not.toThrow();
  });
});

describe('firePixelPurchase()', () => {
  it('fires the Pixel with the supplied deterministic id and never posts to the backend', async () => {
    const { firePixelPurchase } = await import('../src/lib/analytics');
    const contents = {
      content_type: 'product' as const,
      content_ids: ['v1'],
      contents: [{ id: 'v1', quantity: 2, item_price: 500 }],
      num_items: 2,
    };
    firePixelPurchase({ eventId: 'purchase:FB-1', value: 850, contents });
    expect(firstCall()[1]).toBe('Purchase');
    expect((firstCall()[3] as { eventID: string }).eventID).toBe('purchase:FB-1');
    // Same content fields as the server copy, so Meta deduplicates the pair (§6.4).
    expect(firstCall()[2]).toEqual({
      value: 850,
      currency: 'BDT',
      content_type: 'product',
      content_ids: ['v1'],
      contents: [{ id: 'v1', quantity: 2, item_price: 500 }],
      num_items: 2,
    });
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('still fires value and currency when the backend sent no contents', async () => {
    const { firePixelPurchase } = await import('../src/lib/analytics');
    firePixelPurchase({ eventId: 'purchase:FB-2', value: 400, contents: null });
    expect(firstCall()[2]).toEqual({ value: 400, currency: 'BDT', content_type: 'product' });
  });
});

describe('initPixel()', () => {
  const settle = () => new Promise((r) => setTimeout(r, 0));
  const pixelsResponse = (data: unknown) => ({ ok: true, json: async () => ({ data }) });
  const inits = () =>
    ((win.fbq as unknown as { queue: unknown[][] }).queue ?? []).filter((c) => c[0] === 'init').map((c) => c[1]);

  it('loads nothing without managed pixels or an env Pixel ID', async () => {
    delete win.fbq;
    fetchMock.mockResolvedValueOnce(pixelsResponse({ pixelIds: [], managed: false }) as never);
    const { initPixel } = await import('../src/lib/analytics');
    initPixel();
    await settle();
    expect(win.fbq).toBeUndefined();
  });

  it('inits every enabled pixel from the backend, ignoring the env ID, and never sees a token', async () => {
    process.env.NEXT_PUBLIC_META_PIXEL_ID = '9999999999';
    delete win.fbq;
    fetchMock.mockResolvedValueOnce(pixelsResponse({ pixelIds: ['1111111111', '2222222222', 'bad-id'], managed: true }) as never);
    const { initPixel } = await import('../src/lib/analytics');
    initPixel();
    await settle();
    expect((fetchMock.mock.calls[0] as unknown as [string])[0]).toBe('https://api.example.test/api/analytics/pixels');
    expect(inits()).toEqual(['1111111111', '2222222222']);
  });

  it('falls back to NEXT_PUBLIC_META_PIXEL_ID when the backend has no managed pixels', async () => {
    process.env.NEXT_PUBLIC_META_PIXEL_ID = '9999999999';
    delete win.fbq;
    fetchMock.mockResolvedValueOnce(pixelsResponse({ pixelIds: [], managed: false }) as never);
    const { initPixel } = await import('../src/lib/analytics');
    initPixel();
    await settle();
    expect(inits()).toEqual(['9999999999']);
  });

  it('falls back to NEXT_PUBLIC_META_PIXEL_ID when the lookup fails', async () => {
    process.env.NEXT_PUBLIC_META_PIXEL_ID = '9999999999';
    delete win.fbq;
    fetchMock.mockRejectedValueOnce(new Error('offline'));
    const { initPixel } = await import('../src/lib/analytics');
    initPixel();
    await settle();
    expect(inits()).toEqual(['9999999999']);
  });

  it('loads nothing when pixels are managed but all disabled (matches the server)', async () => {
    process.env.NEXT_PUBLIC_META_PIXEL_ID = '9999999999';
    delete win.fbq;
    fetchMock.mockResolvedValueOnce(pixelsResponse({ pixelIds: [], managed: true }) as never);
    const { initPixel } = await import('../src/lib/analytics');
    initPixel();
    await settle();
    expect(win.fbq).toBeUndefined();
  });

  it('replays a track() made while pixel IDs were loading, with the same event_id as the backend copy', async () => {
    delete win.fbq;
    fetchMock.mockResolvedValueOnce(pixelsResponse({ pixelIds: ['1111111111'], managed: true }) as never);
    const { initPixel, track } = await import('../src/lib/analytics');
    initPixel();
    track('PageView', {});
    await settle();
    const queue = (win.fbq as unknown as { queue: unknown[][] }).queue;
    const trackCall = queue.find((c) => c[0] === 'track')!;
    expect(queue.findIndex((c) => c[0] === 'init')).toBeLessThan(queue.indexOf(trackCall));
    const eventPost = fetchMock.mock.calls.find((c) => String((c as unknown as [string])[0]).endsWith('/api/analytics/event'));
    const body = JSON.parse((eventPost as unknown as [string, { body: string }])[1].body);
    expect((trackCall[3] as { eventID: string }).eventID).toBe(body.eventId);
  });

  it('is idempotent: a second call does not fetch, re-init or add a second script', async () => {
    delete win.fbq;
    fetchMock.mockResolvedValue(pixelsResponse({ pixelIds: ['1111111111'], managed: true }) as never);
    const { initPixel } = await import('../src/lib/analytics');
    initPixel();
    initPixel();
    await settle();
    const first = win.fbq;
    initPixel();
    expect(win.fbq).toBe(first);
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect((document.head.appendChild as ReturnType<typeof vi.fn>).mock.calls.length).toBe(1);
    expect(inits()).toEqual(['1111111111']);
  });
});
