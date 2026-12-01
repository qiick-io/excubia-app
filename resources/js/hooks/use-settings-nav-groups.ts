import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useCurrentUrl } from '@/hooks/use-current-url';
import aiSettings from '@/routes/ai-settings';
import apiKeysRoutes from '@/routes/api-keys';
import { edit as editAppearance } from '@/routes/appearance';
import { edit as editSidebar } from '@/routes/appearance/sidebar';
import browserSessions from '@/routes/browser-sessions';
import jobs from '@/routes/jobs';
import { edit as editPerformance } from '@/routes/performance';
import permissions from '@/routes/permissions';
import { edit } from '@/routes/profile';
import { edit as editProject } from '@/routes/project';
import integrationsRoutes from '@/routes/project/integrations';
import { edit as editLocalization } from '@/routes/project/localization';
import { edit as editProjectSecurity } from '@/routes/project/security';
import roles from '@/routes/roles';
import { edit as editSecurity } from '@/routes/security';
import systemRoutes from '@/routes/system';
import type { NavItem } from '@/types';
import { useTranslation } from 'react-i18next';

export type SettingsNavGroup = {
    /** Already translated. */
    label: string;
    items: NavItem[];
};

/**
 * The Settings navigation the current user may open, by section (Account, Project, Access, AI),
 * empty sections left out. The settings layout renders it and the command palette lists every
 * entry as a page (app-ui optional pattern `command-palette`, provider contract), so a settings
 * page added here appears in both with no other change.
 */
export function useSettingsNavGroups(): SettingsNavGroup[] {
    const { t } = useTranslation();
    const { isCurrentOrParentUrl } = useCurrentUrl();
    const { can } = useCan();

    const accountNavItems: NavItem[] = [
        {
            title: t('settings.layout.profile'),
            href: edit(),
            icon: null,
        },
        {
            title: t('settings.layout.security'),
            href: editSecurity(),
            icon: null,
        },
        {
            title: t('settings.browserSessions.title'),
            href: browserSessions.index(),
            icon: null,
        },
        // Personal API keys (#315): every user manages their own.
        {
            title: t('settings.layout.apiKeys'),
            href: apiKeysRoutes.index.url(),
            icon: null,
        },
    ];

    // Integrations needs `can-manage-alerts` (#22), the other project pages `can-manage-project-settings`.
    const integrationsNavItem: NavItem[] = can(PermissionEnum.CanManageAlerts)
        ? [
              {
                  title: t('settings.layout.integrations'),
                  href: integrationsRoutes.edit.url(),
                  icon: null,
              },
          ]
        : [];

    const projectNavItems: NavItem[] = can(
        PermissionEnum.CanManageProjectSettings,
    )
        ? [
              {
                  title: t('settings.layout.general'),
                  href: editProject(),
                  icon: null,
              },
              {
                  title: t('settings.layout.localization'),
                  href: editLocalization(),
                  icon: null,
              },
              {
                  title: t('settings.layout.authSecurity'),
                  href: editProjectSecurity(),
                  icon: null,
              },
              ...integrationsNavItem,
              {
                  title: t('settings.layout.appearance'),
                  href: editAppearance(),
                  icon: null,
              },
              {
                  title: t('settings.layout.sidebar'),
                  href: editSidebar(),
                  icon: null,
              },
              {
                  title: t('settings.layout.performance'),
                  href: editPerformance(),
                  icon: null,
              },
          ]
        : integrationsNavItem;

    const accessNavItems: NavItem[] = [
        ...(can(PermissionEnum.CanShowRoles)
            ? [
                  {
                      title: t('settings.layout.roles'),
                      href: roles.index.url(),
                      icon: null,
                  },
              ]
            : []),
        ...(can(PermissionEnum.CanShowPermissions)
            ? [
                  {
                      title: t('settings.layout.permissions'),
                      href: permissions.index.url(),
                      icon: null,
                  },
              ]
            : []),
        ...(can(PermissionEnum.CanShowJobs)
            ? [
                  {
                      title: t('settings.layout.jobs'),
                      href: jobs.index.url(),
                      icon: null,
                  },
              ]
            : []),
        ...(can(PermissionEnum.CanShowSystem)
            ? [
                  {
                      title: t('settings.layout.system'),
                      href: systemRoutes.index.url(),
                      icon: null,
                  },
              ]
            : []),
    ];

    // AI group, as externa-core's: one entry, Settings → AI (#331). Its page holds the assistant
    // tools (`can-manage-project-settings`) and the AI prices section (`can-manage-alerts`), whose
    // price table (#129) is a sub-page, so the entry stays active there.
    const aiNavItems: NavItem[] =
        can(PermissionEnum.CanManageProjectSettings) ||
        can(PermissionEnum.CanManageAlerts)
            ? [
                  {
                      title: t('settings.layout.general'),
                      href: aiSettings.edit.url(),
                      icon: null,
                      isActive: isCurrentOrParentUrl(aiSettings.edit.url()),
                  },
              ]
            : [];

    return [
        { label: t('settings.layout.sectionAccount'), items: accountNavItems },
        { label: t('settings.layout.sectionProject'), items: projectNavItems },
        { label: t('settings.layout.sectionAccess'), items: accessNavItems },
        { label: t('settings.layout.sectionAi'), items: aiNavItems },
    ].filter((group) => group.items.length > 0);
}
