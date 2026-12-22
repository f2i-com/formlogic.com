import { describe, expect, it } from 'vitest';
import { scaleRange } from './scaleRange';

describe('the range of a scale', () => {
  it('reads what the builder stores before what a pack stores', () => {
    expect(scaleRange({ scaleStart: 0, scaleEnd: 5, min: 1, max: 30 })).toEqual({ start: 0, end: 5 });
  });
  it('reads a pack scale, a zero start included', () => {
    expect(scaleRange({ min: 1, max: 30 })).toEqual({ start: 1, end: 30 });
    expect(scaleRange({ min: 0, max: 10 })).toEqual({ start: 0, end: 10 });
  });
  it('is 1 to 10 when nothing is set', () => {
    expect(scaleRange({})).toEqual({ start: 1, end: 10 });
    expect(scaleRange(undefined)).toEqual({ start: 1, end: 10 });
  });
});
