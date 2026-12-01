import { router, usePage } from '@inertiajs/react';
import {
    Bug,
    FolderKanban,
    FolderTree,
    MoonStar,
    PanelRight,
    ShieldAlert,
    ShieldCheck,
    Sun,
    User,
    UsersRound,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useCallback, useEffect, useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { CommandPalette } from '@/components/command-palette';
import type { CommandPaletteGroup } from '@/components/command-palette';
import { projectAvatarIcon } from '@/components/projects/project-avatar';
import { checkLabel } from '@/components/reports/check-details';
import { PermissionEnum } from '@/enums/permission-enum';
import { useAppearance } from '@/hooks/use-appearance';
import { useCan } from '@/hooks/use-can';
import { useNavModules } from '@/hooks/use-nav-modules';
import { useSettingsNavGroups } from '@/hooks/use-settings-nav-groups';
import { toggleAiAssistant } from '@/lib/ai-open';
import {
    clearCommandPaletteRecents,
    commandPaletteRecentStorageKey,
} from '@/lib/command-palette-recents';
import { navigationCommandPaletteItems } from '@/lib/command-palette-search';
import { toUrl } from '@/lib/utils';
import { search as searchRoute } from '@/routes';

/** Server result groups (`GlobalSearchService`) and how the palette shows them. */
const SEARCH_GROUP_ICONS: Record<string, LucideIcon> = {
    projects: FolderKanban,
    exceptions: Bug,
    findings: ShieldAlert,
    projectGroups: FolderTree,
    users: User,
    groups: UsersRound,
    roles: ShieldCheck,
};

type SearchAnswer = {
    groups: {
        type: string;
        items: {
            id: string;
            label: string;
            description: string | null;
            url: string;
            /** Project results (#287): the slug for the colour and the logo. */
            avatar: { slug: string; logoUrl: string | null } | null;
        }[];
    }[];
};

/**
 * Excubia's command palette (#274, app-ui optional pattern `command-palette`, provider contract).
 * Pages are generated from the menus the user sees, the sidebar modules and every Settings entry
 * by section, so a page added to a menu is in the palette too; a few actions; and the records
 * of the server search (projects, exceptions, findings, project groups, users, groups, roles),
 * which returns only what the user may open.
 */
export function AppCommandPalette({
    open,
    onOpenChange,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTranslation();
    const { can } = useCan();
    const { isAssistantEnabled, auth } = usePage().props;
    const recentStorageKey = commandPaletteRecentStorageKey(
        auth.user?.public_id ?? 'guest',
    );

    // Another user signed in on this browser: drop every recent list but theirs.
    useEffect(() => {
        clearCommandPaletteRecents(recentStorageKey);
    }, [recentStorageKey]);
    const { resolvedAppearance, updateAppearance } = useAppearance();
    const navModules = useNavModules();
    const settingsNavGroups = useSettingsNavGroups();

    const groups = useMemo<CommandPaletteGroup[]>(() => {
        const isDark = resolvedAppearance === 'dark';

        return [
            {
                id: 'pages',
                heading: t('palette.groups.pages'),
                items: navigationCommandPaletteItems(
                    navModules.map((module) => ({
                        title: t(module.titleKey),
                        href: toUrl(module.href),
                        icon: module.icon,
                        items:
                            module.id === 'settings'
                                ? settingsNavGroups.map((group) => ({
                                      title: group.label,
                                      items: group.items.map((item) => ({
                                          title: item.title,
                                          href: toUrl(item.href),
                                      })),
                                  }))
                                : undefined,
                    })),
                ),
            },
            {
                id: 'actions',
                heading: t('palette.groups.actions'),
                items: [
                    ...(isAssistantEnabled && can(PermissionEnum.CanUseAi)
                        ? [
                              {
                                  id: 'action:assistant-panel',
                                  label: t('palette.actions.assistantPanel'),
                                  icon: PanelRight,
                                  onSelect: toggleAiAssistant,
                              },
                          ]
                        : []),
                    {
                        id: 'action:appearance',
                        label: isDark
                            ? t('palette.actions.lightMode')
                            : t('palette.actions.darkMode'),
                        icon: isDark ? Sun : MoonStar,
                        onSelect: () =>
                            updateAppearance(isDark ? 'light' : 'dark'),
                    },
                ],
            },
        ];
    }, [
        t,
        can,
        navModules,
        settingsNavGroups,
        isAssistantEnabled,
        resolvedAppearance,
        updateAppearance,
    ]);

    const search = useCallback(
        async (
            query: string,
            signal: AbortSignal,
        ): Promise<CommandPaletteGroup[]> => {
            const response = await fetch(
                searchRoute.url({ query: { query } }),
                {
                    signal,
                    headers: { Accept: 'application/json' },
                },
            );

            if (!response.ok) {
                throw new Error(`Search failed: ${response.status}`);
            }

            const answer = (await response.json()) as SearchAnswer;

            return answer.groups.map((group) => ({
                id: group.type,
                heading: t(`palette.groups.${group.type}`),
                items: group.items.map((item) => ({
                    id: item.id,
                    // A finding's label is its check id, named as the report pages name it.
                    label:
                        group.type === 'findings'
                            ? checkLabel(t, item.label)
                            : item.label,
                    description: item.description ?? undefined,
                    icon: item.avatar
                        ? projectAvatarIcon({
                              ...item.avatar,
                              name: item.label,
                          })
                        : SEARCH_GROUP_ICONS[group.type],
                    href: item.url,
                })),
            }));
        },
        [t],
    );

    return (
        <CommandPalette
            open={open}
            onOpenChange={onOpenChange}
            groups={groups}
            search={search}
            onNavigate={(href) => router.visit(href)}
            recentStorageKey={recentStorageKey}
        />
    );
}
