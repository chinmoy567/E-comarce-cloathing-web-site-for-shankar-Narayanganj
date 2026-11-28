'use client';

import { useState, type FormEvent } from 'react';
import { apiPatch, apiPost, ApiClientError } from '@/lib/apiClient';
import type { MetaPixelView } from '@/lib/admin/types';
import { Button } from '@/components/admin/Button';
import { FormField } from '@/components/admin/FormField';
import { ToggleField } from '@/components/admin/ToggleField';

/**
 * Add / edit one Meta pixel. The access token field is write-only: it always starts empty, is
 * never pre-filled from the server (the server never sends it), and is cleared after saving.
 * When editing, leaving it empty keeps the saved token. All checks are repeated server-side.
 */
export function MetaPixelForm({
  pixel,
  onSaved,
  onCancel,
}: {
  pixel?: MetaPixelView;
  onSaved: (message: string) => void;
  onCancel: () => void;
}) {
  const editing = Boolean(pixel);
  const [label, setLabel] = useState(pixel?.label ?? '');
  const [pixelId, setPixelId] = useState(pixel?.pixelId ?? '');
  const [accessToken, setAccessToken] = useState('');
  const [testEventCode, setTestEventCode] = useState(pixel?.testEventCode ?? '');
  const [isEnabled, setIsEnabled] = useState(pixel?.isEnabled ?? true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiClientError | null>(null);
  const [formError, setFormError] = useState<string | null>(null);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (busy) return;
    setBusy(true);
    setError(null);
    setFormError(null);
    try {
      const token = accessToken.trim();
      if (editing && pixel) {
        await apiPatch(`/api/admin/meta-pixels/${pixel.id}`, {
          label: label.trim(),
          pixelId: pixelId.trim(),
          testEventCode: testEventCode.trim(),
          isEnabled,
          ...(token ? { accessToken: token } : {}),
        });
      } else {
        await apiPost('/api/admin/meta-pixels', {
          label: label.trim(),
          pixelId: pixelId.trim(),
          accessToken: token,
          testEventCode: testEventCode.trim(),
          isEnabled,
        });
      }
      setAccessToken('');
      onSaved(editing ? 'Pixel updated.' : 'Pixel added.');
    } catch (err) {
      if (err instanceof ApiClientError) {
        setError(err);
        if (!err.details.length || err.status !== 400) setFormError(err.status === 403 ? 'You do not have permission to change Meta tracking.' : err.message);
      } else {
        setFormError('Could not reach the server. Please try again.');
      }
    } finally {
      setBusy(false);
    }
  }

  const idPrefix = pixel ? `pixel-${pixel.id}` : 'pixel-new';

  return (
    <form onSubmit={(e) => void submit(e)} className="rounded-lg border border-border bg-background p-lg" noValidate>
      <h2 className="mb-lg text-lg font-semibold">{editing ? `Edit ${pixel!.label}` : 'Add a pixel'}</h2>

      <FormField
        id={`${idPrefix}-label`}
        label="Name"
        required
        maxLength={80}
        value={label}
        onChange={(e) => setLabel(e.target.value)}
        error={error?.fieldError('label')}
        placeholder="e.g. Main Facebook page"
      />
      <FormField
        id={`${idPrefix}-pixel-id`}
        label="Pixel ID (Dataset ID)"
        required
        inputMode="numeric"
        autoComplete="off"
        value={pixelId}
        onChange={(e) => setPixelId(e.target.value)}
        error={error?.fieldError('pixelId')}
      />
      <FormField
        id={`${idPrefix}-token`}
        label={editing ? 'Conversions API access token (leave empty to keep the saved token)' : 'Conversions API access token'}
        required={!editing}
        type="password"
        autoComplete="new-password"
        spellCheck={false}
        value={accessToken}
        onChange={(e) => setAccessToken(e.target.value)}
        error={error?.fieldError('accessToken')}
      />
      <p className="-mt-md mb-lg text-xs text-text-secondary">
        The token is stored encrypted and is never shown again after you save.
        {editing && ' A token is saved for this pixel.'}
      </p>
      <FormField
        id={`${idPrefix}-test-code`}
        label="Test event code (optional)"
        autoComplete="off"
        value={testEventCode}
        onChange={(e) => setTestEventCode(e.target.value)}
        error={error?.fieldError('testEventCode')}
        placeholder="e.g. TEST12345"
      />
      <p className="-mt-md mb-lg text-xs text-text-secondary">
        Only for testing in Events Manager → Test events. Remove it before going live, or events will not count.
      </p>
      <ToggleField id={`${idPrefix}-enabled`} label="Enabled" checked={isEnabled} onChange={setIsEnabled} />

      {formError && (
        <p role="alert" className="mb-md text-sm text-error">
          {formError}
        </p>
      )}

      <div className="flex flex-col gap-sm md:flex-row">
        <Button type="submit" loading={busy}>
          {editing ? 'Save changes' : 'Add pixel'}
        </Button>
        <Button type="button" variant="secondary" onClick={onCancel} disabled={busy}>
          Cancel
        </Button>
      </div>
    </form>
  );
}
