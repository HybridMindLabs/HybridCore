/**
 * Decide whether a navigation href should be handled by Inertia's <Link> (SPA
 * navigation) or a plain <a> element (external origin, new tab, or hash/mailto).
 */
export function isInternalHref(href: string, target?: string | null): boolean {
    if (!href || target === '_blank') return false;
    if (href.startsWith('#') || href.startsWith('mailto:') || href.startsWith('tel:')) return false;
    if (href.startsWith('/') && !href.startsWith('//')) return true;
    if (typeof window === 'undefined') return false;

    try {
        return new URL(href, window.location.origin).origin === window.location.origin;
    } catch {
        return false;
    }
}
