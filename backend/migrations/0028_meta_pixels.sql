-- 0028_meta_pixels.sql — admin-managed Meta Pixel / Conversions API destinations (spec 18 extension)
--
-- The store owner adds their own Pixel ID + CAPI access token from the admin portal, with no
-- redeploy. Every enabled row receives every event; when the table is empty the backend falls
-- back to the META_PIXEL_ID / META_CAPI_ACCESS_TOKEN environment values.
--
-- The access token is stored ONLY as AES-256-GCM ciphertext (format v1:<iv>:<tag>:<ciphertext>,
-- base64 parts). The key lives in the backend env var META_TOKEN_ENCRYPTION_KEY and never in the
-- database, so a database dump alone cannot reveal a token.
--
-- Idempotent (IF NOT EXISTS / IF EXISTS) so a re-run against a schema that already has these
-- objects is harmless. The runner wraps this file in BEGIN/COMMIT.

CREATE TABLE IF NOT EXISTS meta_pixels (
  id                       uuid        NOT NULL DEFAULT gen_random_uuid(),
  label                    text        NOT NULL,
  pixel_id                 text        NOT NULL,
  access_token_ciphertext  text        NOT NULL,
  test_event_code          text        NULL,
  is_enabled               boolean     NOT NULL DEFAULT true,
  created_by               uuid        NULL,
  created_at               timestamptz NOT NULL DEFAULT now(),
  updated_at               timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT meta_pixels_pkey PRIMARY KEY (id),
  CONSTRAINT meta_pixels_pixel_id_key UNIQUE (pixel_id),
  CONSTRAINT meta_pixels_created_by_fkey FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT meta_pixels_label_len CHECK (char_length(btrim(label)) BETWEEN 1 AND 80),
  CONSTRAINT meta_pixels_pixel_id_format CHECK (pixel_id ~ '^[0-9]{5,20}$'),
  CONSTRAINT meta_pixels_ciphertext_format CHECK (access_token_ciphertext LIKE 'v1:%'),
  CONSTRAINT meta_pixels_test_code_format CHECK (test_event_code IS NULL OR test_event_code ~ '^[A-Za-z0-9_-]{1,64}$')
);

-- The CAPI sender and the public pixel-id endpoint read only enabled rows.
CREATE INDEX IF NOT EXISTS meta_pixels_enabled_idx ON meta_pixels (created_at) WHERE is_enabled;

-- Per-destination outcome: each CAPI send now records the Meta pixel id it went to.
-- Plain text, not a foreign key, so the log survives a pixel being deleted.
ALTER TABLE meta_event_log ADD COLUMN IF NOT EXISTS pixel_id text NULL;

CREATE INDEX IF NOT EXISTS meta_event_log_pixel_sent_idx ON meta_event_log (pixel_id, sent_at DESC);

-- Purchase stays exactly-once (08-analytics-meta §6.3), now per order AND destination: each pixel
-- receives a given order's Purchase at most once. Rows written before this migration have a NULL
-- pixel_id, which COALESCE folds into one slot, so they keep blocking a re-send exactly as before.
DROP INDEX IF EXISTS meta_event_log_purchase_once_idx;
CREATE UNIQUE INDEX IF NOT EXISTS meta_event_log_purchase_once_per_pixel_idx
  ON meta_event_log (order_id, (COALESCE(pixel_id, '')))
  WHERE event_name = 'Purchase' AND order_id IS NOT NULL;
