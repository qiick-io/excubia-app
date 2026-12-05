import { usePage } from '@inertiajs/react';
import {
    AppWindow,
    Bot,
    Bug,
    Gauge,
    Globe,
    History,
    Info,
    KeyRound,
    ListTodo,
    LockKeyhole,
    Palette,
    PanelLeft,
    Plug,
    Server,
    Shield,
    User,
    Users,
} from 'lucide-react';
import type { ComponentProps, ElementType } from 'react';
import { useTranslation } from 'react-i18next';
import type { SettingsNavigation } from '@/components/settings-navigation';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useCurrentUrl } from '@/hooks/use-current-url';
import navigation from '@/layouts/settings/settings-navigation.json';
import aiSettings from '@/routes/ai-settings';
import apiKeysRoutes from '@/routes/api-keys';
import { edit as editAppearance } from '@/routes/appearance';
import { edit as editSidebar } from '@/routes/appearance/sidebar';
import browserSessions from '@/routes/browser-sessions';
import connectedApps from '@/routes/connected-apps';
import jobs from '@/routes/jobs';
import { edit as editPerformance } from '@/routes/performance';
import permissions from '@/routes/permissions';
import { edit as editProfile } from '@/routes/profile';
import { edit as editProject } from '@/routes/project';
import integrations from '@/routes/project/integrations';
import { edit as editLocalization } from '@/routes/project/localization';
import { edit as editProjectSecurity } from '@/routes/project/security';
import roles from '@/routes/roles';
import { edit as editSecurity } from '@/routes/security';
import system from '@/routes/system';

const DEFAULT_REPORT_BUG_URL =
    'https://github.com/qiick-io/excubia-app/issues/new?template=bug_report.yml';

/** Supplies routes and access checks for the entries in the fleet settings manifest. */
export function useSettingsNavLinks(): ComponentProps<
    typeof SettingsNavigation
>['links'] {
    const { projectSettings } = usePage().props;
    const { can } = useCan();
    const { isCurrentUrl, isCurrentOrParentUrl } = useCurrentUrl();
    const canManageInstance = can(PermissionEnum.CanManageProjectSettings);
    const canManageIntegrations = can(PermissionEnum.CanManageAlerts);

    const link = (href: string, icon: ElementType) => ({
        href,
        icon,
        isActive: isCurrentUrl(href),
    });

    return {
        profile: link(editProfile.url(), User),
        security: link(editSecurity.url(), Shield),
        sessions: link(browserSessions.index.url(), History),
        // AppWindow for apps with account access; Plug stays on Integrations (outgoing).
        'connected-apps': link(connectedApps.index.url(), AppWindow),
        'api-keys': link(apiKeysRoutes.index.url(), KeyRound),
        ...(canManageInstance && {
            general: link(editProject.url(), Info),
            localization: link(editLocalization.url(), Globe),
            'authentication-security': link(
                editProjectSecurity.url(),
                LockKeyhole,
            ),
            appearance: link(editAppearance.url(), Palette),
            sidebar: link(editSidebar.url(), PanelLeft),
            performance: link(editPerformance.url(), Gauge),
        }),
        ...(canManageIntegrations && {
            integrations: link(integrations.edit.url(), Plug),
        }),
        ...(can(PermissionEnum.CanShowRoles) && {
            roles: link(roles.index.url(), Users),
        }),
        ...(can(PermissionEnum.CanShowPermissions) && {
            permissions: link(permissions.index.url(), Shield),
        }),
        ...(can(PermissionEnum.CanShowJobs) && {
            jobs: link(jobs.index.url(), ListTodo),
        }),
        ...(can(PermissionEnum.CanShowSystem) && {
            system: link(system.index.url(), Server),
        }),
        ...((canManageInstance || canManageIntegrations) && {
            'ai-general': {
                href: aiSettings.edit.url(),
                icon: Bot,
                isActive: isCurrentOrParentUrl(aiSettings.edit.url()),
            },
        }),
        'report-a-bug': {
            href:
                projectSettings.reportBugUrl?.trim() || DEFAULT_REPORT_BUG_URL,
            icon: Bug,
        },
    };
}

/** Makes the same permission-gated settings pages searchable in the command palette. */
export function useSettingsNavGroups() {
    const { t } = useTranslation();
    const links = useSettingsNavLinks();

    return navigation.groups
        .map((group) => ({
            label: t(`settingsNavigation.groups.${group.id}`),
            items: group.items.flatMap((item) => {
                const itemLink = links[item.id];

                return itemLink
                    ? [
                          {
                              title: t(`settingsNavigation.items.${item.id}`),
                              href: itemLink.href,
                          },
                      ]
                    : [];
            }),
        }))
        .filter((group) => group.items.length > 0);
}
