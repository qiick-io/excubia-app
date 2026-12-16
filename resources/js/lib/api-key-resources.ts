import type { TFunction } from 'i18next';
import type { ApiKeyScopeResource } from '@/components/api-keys/api-key-scope-picker';

/** Labels and available actions for Excubia's key and consent pickers. */
export function apiKeyResources(
    scopes: readonly string[],
    t: TFunction,
): ApiKeyScopeResource[] {
    const resources: Array<{
        resource: string;
        label: string;
        description: string;
    }> = [
        {
            resource: 'projects',
            label: t('settings.apiKeys.resources.projects'),
            description: t('settings.apiKeys.resourceDescriptions.projects'),
        },
        {
            resource: 'reports',
            label: t('settings.apiKeys.resources.reports'),
            description: t('settings.apiKeys.resourceDescriptions.reports'),
        },
        {
            resource: 'exceptions',
            label: t('settings.apiKeys.resources.exceptions'),
            description: t('settings.apiKeys.resourceDescriptions.exceptions'),
        },
        {
            resource: 'findings',
            label: t('settings.apiKeys.resources.findings'),
            description: t('settings.apiKeys.resourceDescriptions.findings'),
        },
        {
            resource: 'runtime',
            label: t('settings.apiKeys.resources.runtime'),
            description: t('settings.apiKeys.resourceDescriptions.runtime'),
        },
        {
            resource: 'alerts',
            label: t('settings.apiKeys.resources.alerts'),
            description: t('settings.apiKeys.resourceDescriptions.alerts'),
        },
        {
            resource: 'maintenance-windows',
            label: t('settings.apiKeys.resources.maintenanceWindows'),
            description: t(
                'settings.apiKeys.resourceDescriptions.maintenanceWindows',
            ),
        },
    ];

    return resources.map(({ resource, label, description }) => ({
        resource,
        label,
        description,
        availableActions: (['read', 'write'] as const).filter((action) =>
            scopes.includes(`${resource}:${action}`),
        ),
    }));
}
