import { Router } from 'express';
import { validate } from '../../middleware/validate.js';
import { ingestAnalyticsEvent, listPublicPixelsController } from '../../controllers/analytics.controller.js';
import { analyticsEventRequestSchema } from '../../validation/analytics.validation.js';

export function createAnalyticsRoutes(): Router {
  const router = Router();

  router.post('/event', validate({ body: analyticsEventRequestSchema }), ingestAnalyticsEvent);
  // Pixel IDs for the storefront's browser Pixel — public by nature, never a token (§6.7).
  router.get('/pixels', listPublicPixelsController);

  return router;
}
