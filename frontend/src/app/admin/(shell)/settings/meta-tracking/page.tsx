'use client';

import { useCallback, useEffect, useState } from 'react';
import { apiDelete, apiGet, apiPatch, apiPost, ApiClientError } from '@/lib/apiClient';
import { useAdminSession } from '@/lib/admin/session';
import type { MetaPixelsOverview, MetaPixelView, MetaTestEventResult } from '@/lib/admin/types';
import { Button } from '@/components/admin/Button';
import { ConfirmDialog } from '@/components/admin/homepage/ConfirmDialog';
import { MetaPixelForm } from '@/components/admin/meta/MetaPixelForm';

type Mode = { kind: 'none' } | { kind: 'add' } | { kind: 'edit'; pixel: MetaPixelView } | { kind: 'delete'; pixel: MetaPixelView };

const STATUS_CLASSES: Record<'SENT' | 'FAILED' | 'SKIPPED', string> = {
  SENT: 'bg-accent/10 text-accent',
  FAILED: 'bg-error/10 text-error',
  SKIPPED: 'bg-surface text-text-secondary',
};

function formatDateTime(iso: string): string {
  return new Date(iso).toLocaleString('en-GB', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

function messageFor(err: unknown): string {
  if (err instanceof ApiClientError) {
    return err.status === 403 ? 'You do not have permission to change Meta tracking.' : err.message;
  }
  return 'Could not reach the server. Please try again.';
}

/**
 * Admin → Settings → Meta Tracking. `system.configure` only (Admin). The nav entry is hidden for
 * anyone without it (UX only); the backend is the real gate and a 403 shows a no-access state.
 * Access tokens are write-only: this page never receives or displays one.
 */
export default function MetaTrackingPage() {
  const { hasPermission } = useAdminSession();
  const allowed = hasPermission('system.configure');

  const [data, setData] = useState<MetaPixelsOverview | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [denied, setDenied] = useState(false);
  const [mode, setMode] = useState<Mode>({ kind: 'none' });
  const [announcement, setAnnouncement] = useState('');
  const [actionError, setActionError] = useState<string | null>(null);
  const [busyId, setBusyId] = useState<string | null>(null);
  const [testResults, setTestResults] = useState<Record<string, MetaTestEventResult>>({});

  const load = useCallback(async (signal?: AbortSignal) => {
    setError(null);
    try {
      setData(await apiGet<MetaPixelsOverview>('/api/admin/meta-pixels', { signal }));
    } catch (err) {
      if (signal?.aborted) return;
      if (err instanceof ApiClientError && err.status === 403) setDenied(true);
      else setError(messageFor(err));
    }
  }, []);

  useEffect(() => {
    if (!allowed) return;
    const controller = new AbortController();
    void load(controller.signal);
    return () => controller.abort();
  }, [allowed, load]);

  async function done(message: string) {
    setMode({ kind: 'none' });
    setAnnouncement('');
    await load();
    setAnnouncement(message);
  }

  async function run(pixel: MetaPixelView, action: () => Promise<void>) {
    if (busyId) return;
    setBusyId(pixel.id);
    setActionError(null);
    try {
      await action();
    } catch (err) {
      setActionError(messageFor(err));
    } finally {
      setBusyId(null);
    }
  }

  const toggle = (pixel: MetaPixelView) =>
    run(pixel, async () => {
      await apiPatch(`/api/admin/meta-pixels/${pixel.id}`, { isEnabled: !pixel.isEnabled });
      await done(pixel.isEnabled ? `${pixel.label} disabled.` : `${pixel.label} enabled.`);
    });

  const remove = (pixel: MetaPixelView) =>
    run(pixel, async () => {
      await apiDelete(`/api/admin/meta-pixels/${pixel.id}`);
      await done(`${pixel.label} deleted.`);
    });

  const sendTest = (pixel: MetaPixelView) =>
    run(pixel, async () => {
      const result = await apiPost<MetaTestEventResult>(`/api/admin/meta-pixels/${pixel.id}/test-event`, {});
      setTestResults((prev) => ({ ...prev, [pixel.id]: result }));
      await load();
      setAnnouncement(result.status === 'SENT' ? `Test event sent to ${pixel.label}.` : `Test event to ${pixel.label} failed.`);
    });

  if (!allowed || denied) {
    return (
      <div>
        <h1 className="mb-lg text-xl font-bold md:text-[28px]">Meta Tracking</h1>
        <p role="alert" className="text-text-secondary">
          You do not have access to Meta tracking settings.
        </p>
      </div>
    );
  }

  return (
    <div>
      <div className="mb-lg flex flex-wrap items-center justify-between gap-md">
        <h1 className="text-xl font-bold md:text-[28px]">Meta Tracking</h1>
        <Button type="button" onClick={() => setMode({ kind: 'add' })} disabled={data === null || mode.kind !== 'none'}>
          Add pixel
        </Button>
      </div>

      <p className="mb-lg text-sm text-text-secondary">
        Every enabled pixel receives the store&apos;s Meta events (page views, product views, add to cart, checkout and
        confirmed purchases), both from the browser and from the server. Find the Pixel ID and generate a Conversions API
        access token in Meta Events Manager → Data sources → your pixel → Settings.
      </p>

      <p role="status" aria-live="polite" className="mb-md text-sm font-semibold text-accent">
        {announcement}
      </p>

      {data === null && !error && <p className="text-text-secondary">Loading pixels…</p>}
      {error && (
        <div role="alert" className="mb-lg text-error">
          <p>{error}</p>
          <button type="button" onClick={() => void load()} className="mt-xs text-sm font-semibold underline">
            Retry
          </button>
        </div>
      )}
      {actionError && (
        <p role="alert" className="mb-md text-sm text-error">
          {actionError}
        </p>
      )}

      {data?.usingEnvFallback && (
        <div className="mb-lg rounded-lg border border-border bg-surface p-lg text-sm">
          {data.envFallbackConfigured ? (
            <p>
              No pixel is added here yet, so events go to the pixel set in the server configuration. Once you add a
              pixel, only the pixels on this page receive events.
            </p>
          ) : (
            <p>No pixel is set up. Meta events are not being sent. Add a pixel to start tracking.</p>
          )}
        </div>
      )}
      {data && !data.usingEnvFallback && !data.pixels.some((p) => p.isEnabled) && (
        <p role="alert" className="mb-lg text-sm text-error">
          All pixels are disabled. Meta events are not being sent.
        </p>
      )}

      {mode.kind === 'add' && (
        <div className="mb-lg">
          <MetaPixelForm onSaved={(m) => void done(m)} onCancel={() => setMode({ kind: 'none' })} />
        </div>
      )}
      {mode.kind === 'edit' && (
        <div className="mb-lg">
          <MetaPixelForm key={mode.pixel.id} pixel={mode.pixel} onSaved={(m) => void done(m)} onCancel={() => setMode({ kind: 'none' })} />
        </div>
      )}
      {mode.kind === 'delete' && (
        <ConfirmDialog
          title={`Delete ${mode.pixel.label}?`}
          message={`Pixel ${mode.pixel.pixelId} will stop receiving events and its saved token will be erased. This cannot be undone.`}
          confirmLabel="Delete pixel"
          busy={busyId === mode.pixel.id}
          onConfirm={() => void remove(mode.pixel)}
          onCancel={() => setMode({ kind: 'none' })}
        />
      )}

      {data && data.pixels.length > 0 && (
        <ul className="flex flex-col gap-md">
          {data.pixels.map((pixel) => {
            const result = testResults[pixel.id];
            const busy = busyId === pixel.id;
            return (
              <li key={pixel.id} className="rounded-lg border border-border bg-background p-lg">
                <div className="mb-sm flex flex-wrap items-start justify-between gap-sm">
                  <div className="min-w-0">
                    <h2 className="break-words text-base font-semibold">{pixel.label}</h2>
                    <p className="break-all font-mono text-sm text-text-secondary">{pixel.pixelId}</p>
                  </div>
                  <span
                    className={`rounded px-sm py-xs text-xs font-semibold ${pixel.isEnabled ? 'bg-accent/10 text-accent' : 'bg-surface text-text-secondary'}`}
                  >
                    {pixel.isEnabled ? 'Enabled' : 'Disabled'}
                  </span>
                </div>

                <dl className="mb-md grid grid-cols-1 gap-xs text-sm md:grid-cols-2">
                  <div>
                    <dt className="inline text-text-secondary">Access token: </dt>
                    <dd className="inline">Saved (hidden)</dd>
                  </div>
                  <div>
                    <dt className="inline text-text-secondary">Test event code: </dt>
                    <dd className="inline">{pixel.testEventCode ? <span className="font-mono">{pixel.testEventCode}</span> : 'None (live)'}</dd>
                  </div>
                  <div className="md:col-span-2">
                    <dt className="inline text-text-secondary">Latest server event: </dt>
                    <dd className="inline">
                      {pixel.lastEvent ? (
                        <>
                          <span className={`rounded px-xs text-xs font-semibold ${STATUS_CLASSES[pixel.lastEvent.status]}`}>
                            {pixel.lastEvent.status}
                          </span>{' '}
                          {pixel.lastEvent.eventName} · {formatDateTime(pixel.lastEvent.sentAt)}
                          {pixel.lastEvent.status === 'FAILED' && pixel.lastEvent.errorMessage && (
                            <span className="mt-xs block break-words text-xs text-error">{pixel.lastEvent.errorMessage}</span>
                          )}
                        </>
                      ) : (
                        'No events yet'
                      )}
                    </dd>
                  </div>
                </dl>

                {result && (
                  <p role="status" className={`mb-md text-sm ${result.status === 'SENT' ? 'text-accent' : 'text-error'}`}>
                    {result.status === 'SENT'
                      ? result.testEventCodeUsed
                        ? 'Test PageView sent. Check Events Manager → Test events.'
                        : 'Test PageView sent. It counts as a real event because no test event code is set.'
                      : `Test event failed${result.httpStatus ? ` (HTTP ${result.httpStatus})` : ''}: ${result.errorMessage ?? 'unknown error'}`}
                  </p>
                )}

                <div className="flex flex-col gap-sm md:flex-row md:flex-wrap">
                  <Button type="button" variant="secondary" onClick={() => void sendTest(pixel)} loading={busy} disabled={mode.kind !== 'none'}>
                    Send test event
                  </Button>
                  <Button type="button" variant="secondary" onClick={() => setMode({ kind: 'edit', pixel })} disabled={busy || mode.kind !== 'none'}>
                    Edit
                  </Button>
                  <Button type="button" variant="secondary" onClick={() => void toggle(pixel)} disabled={busy || mode.kind !== 'none'}>
                    {pixel.isEnabled ? 'Disable' : 'Enable'}
                  </Button>
                  <Button type="button" variant="destructive" onClick={() => setMode({ kind: 'delete', pixel })} disabled={busy || mode.kind !== 'none'}>
                    Delete
                  </Button>
                </div>
              </li>
            );
          })}
        </ul>
      )}
    </div>
  );
}
