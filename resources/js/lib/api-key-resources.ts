import type { TFunction } from 'i18next';
import type { ApiKeyScopeResource } from '@/components/api-keys/api-key-scope-picker';

/** Labels and available actions for Excubia's key and consent pickers. */
export function apiKeyResources(
    scopes: readonly string[],
    t: TFunction,
): ApiKeyScopeResource[] {
    const labels = {
        projects: t('settings.apiKeys.resources.projects'),
        reports: t('settings.apiKeys.resources.reports'),
        exceptions: t('settings.apiKeys.resources.exceptions'),
        findings: t('settings.apiKeys.resources.findings'),
        runtime: t('settings.apiKeys.resources.runtime'),
        alerts: t('settings.apiKeys.resources.alerts'),
        'maintenance-windows': t(
            'settings.apiKeys.resources.maintenanceWindows',
        ),
    } as const;

    return Object.entries(labels).map(([resource, label]) => ({
        resource,
        label,
        description: t(`settings.apiKeys.resourceDescriptions.${resource}`),
        availableActions: (['read', 'write'] as const).filter((action) =>
            scopes.includes(`${resource}:${action}`),
        ),
    }));
}
