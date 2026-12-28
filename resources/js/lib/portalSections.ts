import type { PortalApp, PortalCategory } from '@/types';

export type PortalSection = {
    key: string;
    kind: 'live' | 'category' | 'development';
    label: string | null;
    apps: PortalApp[];
};

/**
 * ID doesn't say which apps are still in development, but their address does:
 * those run at <app>.dev.thijssensoftware.nl, or on someone's own machine.
 */
export function isInDevelopment(app: PortalApp): boolean {
    let host: string;

    try {
        host = new URL(app.launch_url).hostname;
    } catch {
        return false;
    }

    return (
        host.split('.').slice(1).includes('dev') ||
        host === 'localhost' ||
        host === '127.0.0.1' ||
        host.endsWith('.localhost') ||
        host.endsWith('.test')
    );
}

/**
 * The live apps first, then the live apps of each category, and everything
 * still in development last. Sections without a match are left out.
 */
export function portalSections(
    apps: PortalApp[],
    categories: PortalCategory[],
    query = '',
): PortalSection[] {
    const term = query.trim().toLowerCase();
    const matches = (app: PortalApp) => app.name.toLowerCase().includes(term);
    const live = (app: PortalApp) => matches(app) && !isInDevelopment(app);

    const sections: PortalSection[] = [
        { key: 'live', kind: 'live', label: null, apps: apps.filter(live) },
        ...categories.map((group) => ({
            key: `category:${group.category}`,
            kind: 'category' as const,
            label: group.category,
            apps: group.apps.filter(live),
        })),
        {
            key: 'development',
            kind: 'development',
            label: null,
            apps: [...apps, ...categories.flatMap((group) => group.apps)]
                .filter((app) => matches(app) && isInDevelopment(app))
                .sort((a, b) => a.name.localeCompare(b.name)),
        },
    ];

    return sections.filter((section) => section.apps.length > 0);
}
