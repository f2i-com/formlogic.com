// These files keep their names across releases. Bump the date after recapturing
// them so visits to the tour and docs share a fresh copy in the browser cache.
export function productScreenshot(src: string) {
  return src + '?v=2026-12-16';
}
