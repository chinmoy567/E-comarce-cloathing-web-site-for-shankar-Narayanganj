import { Router } from 'express';
import {
  createMetaPixelController,
  deleteMetaPixelController,
  listMetaPixelsController,
  testMetaPixelController,
  updateMetaPixelController,
} from '../../controllers/admin/metaPixels.controller.js';
import { requirePermission } from '../../middleware/requirePermission.js';
import { validate } from '../../middleware/validate.js';
import {
  createMetaPixelSchema,
  metaPixelIdParamsSchema,
  updateMetaPixelSchema,
} from '../../validation/metaPixels.validation.js';

/**
 * Admin → Meta Tracking (spec 18 extension). `requireAuth('admin')`, the authenticated rate limit
 * and `requirePasswordChanged` are applied at the mount in `admin/index.ts`. Every route needs
 * `system.configure`, which only the Admin role holds (06-rbac §5.18 "System Configuration":
 * Manager No), so a Manager gets 403 before validation runs.
 */
const router = Router();

router.get('/', requirePermission('system.configure'), listMetaPixelsController);
router.post('/', requirePermission('system.configure'), validate({ body: createMetaPixelSchema }), createMetaPixelController);
router.patch(
  '/:id',
  requirePermission('system.configure'),
  validate({ params: metaPixelIdParamsSchema, body: updateMetaPixelSchema }),
  updateMetaPixelController,
);
router.delete('/:id', requirePermission('system.configure'), validate({ params: metaPixelIdParamsSchema }), deleteMetaPixelController);
router.post(
  '/:id/test-event',
  requirePermission('system.configure'),
  validate({ params: metaPixelIdParamsSchema }),
  testMetaPixelController,
);

export default router;
