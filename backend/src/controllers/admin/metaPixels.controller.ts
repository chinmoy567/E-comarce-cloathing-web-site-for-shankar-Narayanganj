import type { NextFunction, Request, Response } from 'express';
import * as metaPixels from '../../services/analytics/metaPixels.service.js';
import type { CreateMetaPixelRequest, UpdateMetaPixelRequest } from '../../validation/metaPixels.validation.js';
import type { ApiSuccess } from '../../types/api.js';

/**
 * Admin Meta pixel manager controllers (`system.configure`). Thin: validation runs in middleware,
 * rules and auditing in `metaPixels.service.ts`. No response ever carries an access token.
 */

function actorOf(req: Request): metaPixels.Actor {
  return { userId: req.actor!.userId, requestId: req.requestId };
}

export async function listMetaPixelsController(_req: Request, res: Response, next: NextFunction): Promise<void> {
  try {
    res.status(200).json({ data: await metaPixels.listPixels() } satisfies ApiSuccess<unknown>);
  } catch (err) {
    next(err);
  }
}

export async function createMetaPixelController(req: Request, res: Response, next: NextFunction): Promise<void> {
  try {
    const result = await metaPixels.createPixel(actorOf(req), req.body as CreateMetaPixelRequest);
    res.status(201).json({ data: result } satisfies ApiSuccess<unknown>);
  } catch (err) {
    next(err);
  }
}

export async function updateMetaPixelController(req: Request, res: Response, next: NextFunction): Promise<void> {
  try {
    const result = await metaPixels.updatePixel(actorOf(req), String(req.params.id), req.body as UpdateMetaPixelRequest);
    res.status(200).json({ data: result } satisfies ApiSuccess<unknown>);
  } catch (err) {
    next(err);
  }
}

export async function deleteMetaPixelController(req: Request, res: Response, next: NextFunction): Promise<void> {
  try {
    await metaPixels.deletePixel(actorOf(req), String(req.params.id));
    res.status(204).end();
  } catch (err) {
    next(err);
  }
}

export async function testMetaPixelController(req: Request, res: Response, next: NextFunction): Promise<void> {
  try {
    const result = await metaPixels.sendTestEvent(actorOf(req), String(req.params.id), {
      ip: req.ip,
      userAgent: req.get('user-agent'),
    });
    res.status(200).json({ data: result } satisfies ApiSuccess<unknown>);
  } catch (err) {
    next(err);
  }
}
