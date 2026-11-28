import { z } from 'zod';

/**
 * Admin Meta pixel manager request schemas. `.strict()` throughout: an unknown field is a 400
 * (11-security-hardening §11.6). Formats mirror the 0028 CHECK constraints so a bad value is a
 * clear 400 here instead of a database error.
 *
 * The access token is accepted on create/update only and is never echoed back by any route.
 */

const labelSchema = z.string().trim().min(1, 'Required.').max(80, 'Must be at most 80 characters.');

/** Meta Pixel / dataset IDs are numeric (currently 15–16 digits). */
const pixelIdSchema = z
  .string()
  .trim()
  .regex(/^[0-9]{8,20}$/, 'Must be the numeric Pixel ID (8–20 digits) from Meta Events Manager.');

/** CAPI access tokens are long opaque strings without spaces (system-user tokens start with "EAA"). */
const accessTokenSchema = z
  .string()
  .trim()
  .min(30, 'This does not look like a Conversions API access token.')
  .max(1024, 'This does not look like a Conversions API access token.')
  .regex(/^[A-Za-z0-9_|-]+$/, 'The token must not contain spaces or symbols. Copy it again from Events Manager.');

/** Events Manager "Test events" code, e.g. TEST12345. Empty string or null clears it. */
const testEventCodeSchema = z
  .union([
    z.literal('').transform(() => null),
    z.string().trim().regex(/^[A-Za-z0-9_-]{1,64}$/, 'Use letters and numbers only, e.g. TEST12345.'),
    z.null(),
  ])
  .optional();

export const metaPixelIdParamsSchema = z.object({ id: z.string().uuid('Must be a valid id.') }).strict();

export const createMetaPixelSchema = z
  .object({
    label: labelSchema,
    pixelId: pixelIdSchema,
    accessToken: accessTokenSchema,
    testEventCode: testEventCodeSchema,
    isEnabled: z.boolean().optional(),
  })
  .strict();
export type CreateMetaPixelRequest = z.infer<typeof createMetaPixelSchema>;

/** Omitting `accessToken` keeps the saved token. */
export const updateMetaPixelSchema = z
  .object({
    label: labelSchema.optional(),
    pixelId: pixelIdSchema.optional(),
    accessToken: accessTokenSchema.optional(),
    testEventCode: testEventCodeSchema,
    isEnabled: z.boolean().optional(),
  })
  .strict()
  .refine((v) => Object.values(v).some((x) => x !== undefined), { message: 'Nothing to update.' });
export type UpdateMetaPixelRequest = z.infer<typeof updateMetaPixelSchema>;
