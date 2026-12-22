import type { FieldProperties } from '../types/form';

/**
 * The first and last point of a scale. The builder stores them as `scaleStart` and `scaleEnd`, the
 * bundled packs and imported forms as `min` and `max`; the server reads them in the same order, so a
 * page never offers an answer that is refused, nor leaves out one that is allowed.
 */
export function scaleRange(properties?: Pick<FieldProperties, 'scaleStart' | 'scaleEnd' | 'min' | 'max'>): { start: number; end: number } {
  return {
    start: properties?.scaleStart ?? properties?.min ?? 1,
    end: properties?.scaleEnd ?? properties?.max ?? 10,
  };
}
