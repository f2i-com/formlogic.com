/** Customer-facing public forms & live hosted apps stay distraction-free without the platform guide. */
export function isGuideHiddenPath(pathname: string): boolean {
  return (
    pathname.startsWith('/form/') ||
    pathname.startsWith('/app/') ||
    pathname.startsWith('/open/app/') ||
    pathname.startsWith('/preview/') ||
    pathname.startsWith('/oauth/') ||
    pathname.startsWith('/sign-in/')
  );
}
