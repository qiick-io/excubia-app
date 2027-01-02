import { router } from '@inertiajs/react';
import { useCallback, useMemo } from 'react';
import { useProgressiveLists } from '@/hooks/use-progressive-lists';
import projectsRoutes from '@/routes/projects';
import type {
    AlertMuteRow,
    MaintenanceWindowRow,
    ProjectAlerts,
} from '@/types/projects';

type AlertLists = { mutes: AlertMuteRow[]; windows: MaintenanceWindowRow[] };

/** The Alerts tab's mutes and maintenance windows, loaded further page by page (#952). */
export function useAlertLists(projectId: string, alerts: ProjectAlerts | null) {
    const initial = useMemo(
        () =>
            alerts === null
                ? null
                : {
                      mutes: {
                          data: alerts.mutes,
                          next: alerts.mutesNext,
                          total: alerts.mutesTotal,
                      },
                      windows: {
                          data: alerts.windows,
                          next: alerts.windowsNext,
                          total: alerts.windowsTotal,
                      },
                  },
        [alerts],
    );
    const pageUrl = useCallback(
        (list: keyof AlertLists, cursor: string) =>
            projectsRoutes.alertLists.show.url(
                { project: projectId, list },
                { query: { cursor } },
            ),
        [projectId],
    );
    const refresh = useCallback(() => router.reload({ only: ['alerts'] }), []);

    return useProgressiveLists<AlertLists>(initial, pageUrl, refresh);
}
