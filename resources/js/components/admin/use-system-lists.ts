import { router } from '@inertiajs/react';
import { useCallback, useMemo } from 'react';
import type { RejectionProject } from '@/components/admin/rejection-projects';
import {
    useProgressiveLists,
    type CursorList,
} from '@/hooks/use-progressive-lists';
import systemRoutes from '@/routes/system';

export type PushRow = {
    name: string;
    slug: string;
    reportAt: string | null;
    isReportStale: boolean;
    runtimeAt: string | null;
    isRuntimeStale: boolean;
    exceptionsAt: string | null;
};

/** A project list of the System page as the server pages it: rows, next cursor, total. */
export type SystemListPage<Row> = {
    projects: Row[];
    projectsNext: CursorList<Row>['next'];
    projectsTotal: number;
};

type SystemLists = {
    pushes: PushRow[];
    rejectedProjects: RejectionProject[];
    ambiguousSchedules: RejectionProject[];
    skippedRuntime: RejectionProject[];
};

const list = <Row>(page: SystemListPage<Row>): CursorList<Row> => ({
    data: page.projects,
    next: page.projectsNext,
    total: page.projectsTotal,
});

/** The System page's project lists, loaded further page by page (#952). */
export function useSystemLists(
    pushes: SystemListPage<PushRow>,
    rejections: {
        projects: RejectionProject[];
        projectsNext: string | null;
        projectsTotal: number;
        ambiguousSchedules: RejectionProject[];
        ambiguousSchedulesNext: string | null;
        ambiguousSchedulesTotal: number;
    },
    skippedRuntime: SystemListPage<RejectionProject>,
) {
    const initial = useMemo(
        () => ({
            pushes: list(pushes),
            rejectedProjects: list(rejections),
            ambiguousSchedules: {
                data: rejections.ambiguousSchedules,
                next: rejections.ambiguousSchedulesNext,
                total: rejections.ambiguousSchedulesTotal,
            },
            skippedRuntime: list(skippedRuntime),
        }),
        [pushes, rejections, skippedRuntime],
    );
    const pageUrl = useCallback(
        (name: keyof SystemLists, cursor: string) =>
            systemRoutes.lists.show.url(name, { query: { cursor } }),
        [],
    );
    const refresh = useCallback(() => router.reload(), []);

    return useProgressiveLists<SystemLists>(initial, pageUrl, refresh);
}
