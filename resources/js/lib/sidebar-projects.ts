import type { SidebarProjects } from '@/types';

/** Empty sidebar until the deferred `sidebarProjects` prop arrives (#663). */
export const EMPTY_SIDEBAR_PROJECTS: SidebarProjects = {
    pinned: [],
    needsAttention: [],
};

export function resolveSidebarProjects(
    sidebarProjects: SidebarProjects | undefined,
): SidebarProjects {
    return sidebarProjects ?? EMPTY_SIDEBAR_PROJECTS;
}
