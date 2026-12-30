import { Link } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import {
    SettingsNavigation,
    settingsNavigationIcons,
} from '@/components/settings-navigation';
import { Separator } from '@/components/ui/separator';
import { useSettingsNavLinks } from '@/hooks/use-settings-nav-groups';
import { cn } from '@/lib/utils';
import navigation from './settings-navigation.json';

type SettingsLayoutProps = PropsWithChildren<{
    /** Wider content pane for tables / matrices (Access pages). */
    wide?: boolean;
}>;

/**
 * Settings section layout with sidebar nav (client-only to avoid SSR mismatch).
 */
export default function SettingsLayout({
    children,
    wide = false,
}: SettingsLayoutProps) {
    const { t } = useTranslation();
    const navigationLinks = useSettingsNavLinks();
    // Fleet icons live on the shared map; the layout attaches them so every
    // settings link uses the same Lucide glyph the registry check expects.
    const links = Object.fromEntries(
        Object.entries(navigationLinks).map(([itemId, link]) => {
            const fleetIcon =
                settingsNavigationIcons[
                    itemId as keyof typeof settingsNavigationIcons
                ];

            return [
                itemId,
                fleetIcon === undefined ? link : { ...link, icon: fleetIcon },
            ];
        }),
    ) as typeof navigationLinks;

    if (typeof window === 'undefined') {
        return null;
    }

    return (
        // The panes scroll independently on desktop so short windows can reach the support link.
        // On mobile the entire column scrolls, leaving room below a tall nav for the content (#209).
        <div className="settings-scroll-area flex min-h-0 flex-1 flex-col overflow-y-auto px-4 py-6 lg:overflow-hidden">
            <Heading
                title={t('settingsNavigation.title')}
                description={t('settings.layout.description')}
            />

            <div className="flex flex-col lg:min-h-0 lg:flex-1 lg:flex-row lg:space-x-12">
                <aside className="w-full max-w-xl shrink-0 lg:w-48 lg:overflow-y-auto">
                    <SettingsNavigation
                        navigation={navigation}
                        links={links}
                        linkComponent={Link}
                    />
                </aside>

                <Separator className="my-6 shrink-0 lg:hidden" />

                {/* Scroll pane on `lg`: sticky Save bars pin to this box, not the viewport. */}
                <div
                    data-test="settings-content"
                    className={cn(
                        'settings-scroll-area min-w-0 lg:min-h-0 lg:flex-1 lg:overflow-y-auto',
                        wide ? 'md:max-w-4xl' : 'md:max-w-2xl',
                    )}
                >
                    <section
                        className={cn(
                            'space-y-12 pb-6',
                            wide ? 'max-w-4xl' : 'max-w-xl',
                        )}
                    >
                        {children}
                    </section>
                </div>
            </div>
        </div>
    );
}
