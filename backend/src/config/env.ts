import { config as loadDotenv } from 'dotenv';
import { z } from 'zod';

loadDotenv();

/**
 * Environment schema (spec 01 §Configuration).
 *
 * A missing or malformed required variable aborts the process with a message
 * naming the variable. The value is NEVER printed (11-security-hardening §11.9).
 */
/** An unset-but-declared variable (`KEY=` in .env) counts as not configured, not as invalid. */
const blankToUndefined = <T extends z.ZodTypeAny>(schema: T) =>
  z.preprocess((v) => (typeof v === 'string' && v.trim() === '' ? undefined : v), schema);

const envSchema = z.object({
  NODE_ENV: z.enum(['development', 'test', 'production']).default('development'),
  PORT: z.coerce.number().int().positive().default(4000),

  SUPABASE_URL: z.string().url('must be a valid URL'),
  SUPABASE_SERVICE_ROLE_KEY: z.string().min(1, 'must not be empty'),

  // Comma-separated allowlist. Wildcard origin is never permitted (§11.5).
  CORS_ALLOWED_ORIGINS: z.string().min(1, 'must not be empty'),

  // Public storefront origin, used for absolute links in outbound email and
  // for the "store's own domain" cta_url check (13-homepage-cms 13.13).
  PUBLIC_SITE_URL: z.string().url('must be a valid URL').default('https://frabrilike.com'),

  LOG_LEVEL: z.enum(['fatal', 'error', 'warn', 'info', 'debug', 'trace']).default('info'),

  // Declared here, consumed from spec 02 onward (withTransaction).
  // The pool cap is explicit because the pg pool and the Supabase client draw on
  // the same instance connection limit.
  DATABASE_URL: z.string().min(1, 'must not be empty'),
  PG_POOL_MAX: z.coerce.number().int().positive().default(10),

  // Spec 03 §Session design. Both secrets sign different token kinds and must
  // never be interchangeable, so they are two variables, not one reused value.
  JWT_ACCESS_SECRET: z.string().min(32, 'must be at least 32 characters'),
  JWT_REFRESH_SECRET: z.string().min(32, 'must be at least 32 characters'),
  ADMIN_ACCESS_TOKEN_TTL_MIN: z.coerce.number().int().positive().default(15),
  ADMIN_REFRESH_TOKEN_TTL_DAYS: z.coerce.number().int().positive().default(7),

  // Spec 04 §11.2/§11.3 — rate-limit store and per-limiter thresholds. Every
  // threshold is env-driven so it can be tuned post-launch with no code edit.
  RATE_LIMIT_STORE: z.enum(['memory', 'redis']).default('memory'),
  REDIS_URL: z.string().min(1).optional(),
  // Number of trusted reverse-proxy hops in front of the app; determines how
  // many entries of X-Forwarded-For are trusted for the limiter's IP key
  // (11-security-hardening §11.4/§11.2 — never trust a spoofable header alone).
  TRUST_PROXY_HOPS: z.coerce.number().int().min(0).default(1),
  REQUEST_TIMEOUT_MS: z.coerce.number().int().positive().default(30_000),

  // 03-payment-order �3.4 / 13 plan: age after which an unconfirmed order surfaces in the
  // 'Stale unconfirmed' view. A filter only � nothing is ever auto-cancelled.
  STALE_ORDER_HOURS: z.coerce.number().int().positive().default(24),

  RL_CUSTOMER_LOGIN_MAX: z.coerce.number().int().positive().default(5),
  RL_CUSTOMER_LOGIN_WINDOW_SEC: z.coerce.number().int().positive().default(900),

  RL_ADMIN_LOGIN_MAX: z.coerce.number().int().positive().default(5),
  RL_ADMIN_LOGIN_WINDOW_SEC: z.coerce.number().int().positive().default(900),
  RL_ADMIN_LOGIN_LOCKOUT_MAX_SEC: z.coerce.number().int().positive().default(3600),

  RL_OTP_REQUEST_MAX: z.coerce.number().int().positive().default(3),
  RL_OTP_REQUEST_WINDOW_SEC: z.coerce.number().int().positive().default(900),

  RL_OTP_VERIFY_MAX: z.coerce.number().int().positive().default(5),

  RL_REGISTRATION_MAX: z.coerce.number().int().positive().default(5),
  RL_REGISTRATION_WINDOW_SEC: z.coerce.number().int().positive().default(3600),

  RL_GUEST_LOOKUP_MAX: z.coerce.number().int().positive().default(5),
  RL_GUEST_LOOKUP_WINDOW_SEC: z.coerce.number().int().positive().default(900),
  RL_GUEST_LOOKUP_LOCKOUT_SEC: z.coerce.number().int().positive().default(1800),

  RL_TRACK_ORDER_MAX: z.coerce.number().int().positive().default(10),
  RL_TRACK_ORDER_WINDOW_SEC: z.coerce.number().int().positive().default(900),

  RL_COUPON_VALIDATE_MAX: z.coerce.number().int().positive().default(10),
  RL_COUPON_VALIDATE_WINDOW_SEC: z.coerce.number().int().positive().default(600),

  RL_RISK_CHECK_MAX: z.coerce.number().int().positive().default(3),
  RL_RISK_CHECK_WINDOW_SEC: z.coerce.number().int().positive().default(900),

  // Spec 16 — courier risk-check provider (BD Courier). Backend-only; never exposed to the browser.
  BD_COURIER_API_KEY: z.string().min(1).optional(),
  BD_COURIER_BASE_URL: z.string().url().default('https://api.bdcourier.com'),

  // Spec 14 — Pathao courier. Backend-only secrets; adapter reports unconfigured when any is missing.
  PATHAO_BASE_URL: z.string().url().default('https://api-hermes.pathao.com'),
  PATHAO_CLIENT_ID: blankToUndefined(z.string().min(1).optional()),
  PATHAO_CLIENT_SECRET: blankToUndefined(z.string().min(1).optional()),
  PATHAO_USERNAME: blankToUndefined(z.string().min(1).optional()),
  PATHAO_PASSWORD: blankToUndefined(z.string().min(1).optional()),
  PATHAO_STORE_ID: blankToUndefined(z.coerce.number().int().positive().optional()),

  // Steadfast courier. Backend-only secrets; the adapter reports unconfigured without both keys.
  // STEADFAST_WEBHOOK_TOKEN is the merchant-panel webhook "Auth token" (Bearer + HMAC key);
  // without it every inbound Steadfast webhook is rejected.
  STEADFAST_BASE_URL: z.string().url().default('https://portal.packzy.com/api/v1'),
  STEADFAST_API_KEY: blankToUndefined(z.string().min(1).optional()),
  STEADFAST_SECRET_KEY: blankToUndefined(z.string().min(1).optional()),
  STEADFAST_WEBHOOK_TOKEN: blankToUndefined(z.string().min(1).optional()),

  RL_AUTH_CEILING_MAX: z.coerce.number().int().positive().default(100),
  RL_AUTH_CEILING_WINDOW_SEC: z.coerce.number().int().positive().default(60),

  RL_PUBLIC_CEILING_MAX: z.coerce.number().int().positive().default(60),
  RL_PUBLIC_CEILING_WINDOW_SEC: z.coerce.number().int().positive().default(60),

  // Spec 08 §6.7 — Meta Pixel ID (public, required for Pixel to load) and
  // Conversions API access token (secret, backend-only, never in frontend env).
  // Both optional — platform runs fine unconfigured (records SKIPPED entries).
  META_PIXEL_ID: z.string().min(1).optional(),
  META_CAPI_ACCESS_TOKEN: z.string().min(1).optional(),
  META_GRAPH_API_VERSION: z.string().min(1).optional(),
  // Events Manager "Test events" code. Development/testing only: when set, every CAPI request
  // carries it and Meta shows the events in the Test events tab instead of counting them.
  META_TEST_EVENT_CODE: blankToUndefined(z.string().min(1).max(64).optional()),
  // AES-256-GCM key (32 bytes, base64) for Meta access tokens saved from the admin portal.
  // Backend-only. If it is lost, saved tokens cannot be decrypted and must be re-entered.
  META_TOKEN_ENCRYPTION_KEY: blankToUndefined(
    z
      .string()
      .refine((v) => Buffer.from(v, 'base64').length === 32, 'must be 32 bytes, base64-encoded')
      .optional(),
  ),

  // Spec 14 parcel weight sent to the courier when no product weight is set.
  // Couriers price by weight, so this is configuration, not a constant in code.
  DEFAULT_PARCEL_WEIGHT_GRAMS: z.coerce.number().int().positive().default(500),

  // Spec 15 courier status sync. A courier refresh for the public Track Order
  // endpoint happens at most once per TTL per shipment (04-courier §4.16: the
  // endpoint must not become a free proxy onto a provider's API).
  TRACK_REFRESH_TTL_SECONDS: z.coerce.number().int().positive().default(300),
  // How many shipments one poll run (scripts/pollCourierStatus.ts) examines.
  COURIER_POLL_BATCH_SIZE: z.coerce.number().int().positive().default(100),
  // A shipment still CREATING after this many minutes was interrupted (process crash or
  // restart mid-call) and is recovered to CREATION_FAILED with its outcome marked unknown.
  // Must stay well above the 30 s courier call timeout so a live call is never swept.
  SHIPMENT_CREATING_TIMEOUT_MINUTES: z.coerce.number().int().min(2).max(1440).default(10),
  // A parcel whose shipment status has not changed for this many days is flagged on the dashboard.
  STUCK_PARCEL_DAYS: z.coerce.number().int().min(1).max(60).default(4),

  // Spec 20 reporting. Required from/to with a maximum span, so no report request can become an
  // unbounded scan (11-security-hardening §11.4). Export files are released only through a short-lived
  // signed URL; EXPORT_MAX_ROWS bounds one CSV job.
  REPORT_MAX_RANGE_DAYS: z.coerce.number().int().positive().default(366),
  REPORT_EXPORT_URL_TTL_SEC: z.coerce.number().int().positive().default(300),
  // Signed-URL lifetime for payment screenshots (spec 06 assumption 5): long enough to render, short enough that a leak is near-useless.
  PAYMENT_PROOF_URL_TTL_SEC: z.coerce.number().int().positive().default(120),
  // Spec 08 §2.5 password-recovery OTP email. All optional: unconfigured, the mailer is a no-op and
  // the recovery endpoints still answer identically (no enumeration), they just deliver nothing.
  SMTP_HOST: z.string().min(1).optional(),
  SMTP_PORT: z.coerce.number().int().positive().default(587),
  SMTP_MAIL: z.string().min(1).optional(),
  SMTP_PASSWORD: z.string().min(1).optional(),
  EMAIL_FROM: z.string().min(1).optional(),
  OTP_TTL_MINUTES: z.coerce.number().int().positive().default(10),
  OTP_MAX_ATTEMPTS: z.coerce.number().int().positive().default(5),
  REPORT_EXPORT_MAX_ROWS: z.coerce.number().int().positive().default(50000),
  RL_REPORT_EXPORT_MAX: z.coerce.number().int().positive().default(5),
  RL_REPORT_EXPORT_WINDOW_SEC: z.coerce.number().int().positive().default(600),
});

export type Env = z.infer<typeof envSchema> & { corsAllowedOrigins: string[] };

/**
 * Parses and validates environment variables.
 *
 * Throws an Error naming only the offending variable names and the reason —
 * never the value of any variable.
 */
export function parseEnv(source: NodeJS.ProcessEnv = process.env): Env {
  const result = envSchema.safeParse(source);

  if (!result.success) {
    const problems = result.error.issues
      .map((issue) => `${issue.path.join('.') || '(root)'}: ${issue.message}`)
      .join('; ');
    throw new Error(`Invalid environment configuration -> ${problems}`);
  }

  const corsAllowedOrigins = result.data.CORS_ALLOWED_ORIGINS.split(',')
    .map((origin) => origin.trim())
    .filter((origin) => origin.length > 0);

  if (corsAllowedOrigins.length === 0) {
    throw new Error('Invalid environment configuration -> CORS_ALLOWED_ORIGINS: must list at least one origin');
  }

  if (corsAllowedOrigins.includes('*')) {
    throw new Error('Invalid environment configuration -> CORS_ALLOWED_ORIGINS: wildcard origin is not permitted');
  }

  return { ...result.data, corsAllowedOrigins };
}

let cached: Env | undefined;

/** The validated environment. Parsed once, on first access. */
export function getEnv(): Env {
  if (!cached) {
    cached = parseEnv();
  }
  return cached;
}

/** Test seam: clears the memoized environment. */
export function resetEnvCache(): void {
  cached = undefined;
}
