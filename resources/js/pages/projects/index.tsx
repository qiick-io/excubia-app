import type { ColumnDef } from '@tanstack/react-table';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { FolderKanban, Plus } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { toast } from '@/lib/toast';
import { DataTable } from '@/components/admin/data-table';
import type { DataTableSort } from '@/components/admin/data-table';
import { DataTableColumnHeader } from '@/components/admin/data-table-column-header';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { NameSlugCell } from '@/components/admin/name-slug-cell';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { PageLayout } from '@/components/layout/page-layout';
import { ProjectAvatar } from '@/components/projects/project-avatar';
import { ProjectFormDrawer } from '@/components/projects/project-form-drawer';
import { ProjectRowActions } from '@/components/projects/project-row-actions';
import type { ProjectRowAction } from '@/components/projects/project-row-actions';
import { PushTokenDialog } from '@/components/projects/push-token-dialog';
import { CHECK_STATUS_VARIANTS } from '@/components/reports/check-details';
import { SeverityCounts } from '@/components/reports/severity-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Drawer } from '@/components/ui/drawer';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { useIsMobile } from '@/hooks/use-mobile';
import AppLayout from '@/layouts/app-layout';
import { filterValuesToParams } from '@/lib/filter-bar';
import type { FilterDefinition, FilterOption } from '@/lib/filter-bar';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import { relativeTime } from '@/lib/report-format';
import { destructiveVisitOptions } from '@/lib/destructive-visit-options';
import { cn } from '@/lib/utils';
import projectGroupsRoutes from '@/routes/project-groups';
import projectsRoutes from '@/routes/projects';
import type { BreadcrumbItem, Paginated, ProjectRow } from '@/types';
import { useDateFormat } from '@/lib/date-format';

/** Server sort fields of `ProjectListService::SORTABLE_COLUMNS` shown as column headers. */
const PROJECT_SORT_FIELDS = [
    'name',
    'health',
    'open_findings',
    'last_report_at',
] as const;

type ProjectSortField = (typeof PROJECT_SORT_FIELDS)[number];

type SortDirection = 'asc' | 'desc';

type Filters = {
    search?: string;
    sort?: string;
    direction?: SortDirection;
    project?: string[];
    group?: string[];
    severity?: string[];
    staleness?: string | null;
};

function isProjectSortField(value: string): value is ProjectSortField {
    return (PROJECT_SORT_FIELDS as readonly string[]).includes(value);
}

type PendingAction = {
    kind: Exclude<ProjectRowAction, 'edit' | 'delete'>;
    project: ProjectRow;
};

/**
 * Registered projects with search, pagination, a create / edit drawer and push token
 * actions. Rotating, revoking and deleting ask for confirmation first. Each row shows the
 * project's health, open findings and failed checks (#293), so the list says which project
 * to open first; health, open findings, name and last report sort on the server.
 */
export default function ProjectsIndex({
    projects: projectsProp,
    filters = {},
    filterOptions,
    canChangeVisibility = false,
    shouldOpenCreateDrawer = false,
    projectGroup,
}: {
    projects: LaravelPaginated<ProjectRow> | Paginated<ProjectRow>;
    filters?: Filters;
    filterOptions: Record<'project' | 'group', FilterOption[]>;
    canChangeVisibility?: boolean;
    shouldOpenCreateDrawer?: boolean;
    projectGroup?: { id: string; name: string } | null;
}) {
    const projects = normalizePaginated(projectsProp);
    const { t, i18n } = useTranslation();
    const dates = useDateFormat();
    const { can } = useCan();
    const isMobile = useIsMobile();
    const canCreate = !projectGroup && can(PermissionEnum.CanCreateProjects);
    const canEdit = can(PermissionEnum.CanEditProjects);
    const canDelete = can(PermissionEnum.CanDeleteProjects);
    const [search, setSearch] = useState(filters.search ?? '');
    const sort: ProjectSortField =
        filters.sort !== undefined && isProjectSortField(filters.sort)
            ? filters.sort
            : 'name';
    const direction: SortDirection = filters.direction ?? 'asc';
    const [drawerOpen, setDrawerOpen] = useState(
        canCreate && shouldOpenCreateDrawer,
    );
    const [editing, setEditing] = useState<ProjectRow | null>(null);
    const [pending, setPending] = useState<PendingAction | null>(null);
    const [confirming, setConfirming] = useState(false);
    const [confirmError, setConfirmError] = useState<string | null>(null);

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () =>
            projectGroup
                ? [
                      {
                          title: t('projectGroups.title'),
                          href: projectGroupsRoutes.index.url(),
                      },
                      {
                          title: projectGroup.name,
                          href: projectGroupsRoutes.projects.index.url(
                              projectGroup.id,
                          ),
                      },
                      {
                          title: t('projects.title'),
                          href: projectGroupsRoutes.projects.index.url(
                              projectGroup.id,
                          ),
                      },
                  ]
                : [
                      {
                          title: t('projects.title'),
                          href: projectsRoutes.index.url(),
                      },
                  ],
        [projectGroup, t],
    );

    useEffect(() => {
        setSearch(filters.search ?? '');
    }, [filters.search]);

    const visit = useFilterBarVisit();
    const onDebouncedSearch = useCallback(
        (value: string): void => visit({ search: value }),
        [visit],
    );

    const changeSort = (nextSort: DataTableSort): void => {
        if (isProjectSortField(nextSort.id)) {
            visit({ sort: nextSort.id, direction: nextSort.direction });
        }
    };

    useDebouncedServerSearch(search, filters.search ?? '', onDebouncedSearch);

    const openDrawer = (project: ProjectRow | null): void => {
        if (project ? !canEdit : !canCreate) {
            return;
        }

        setEditing(project);
        setDrawerOpen(true);
    };

    const closeDrawer = (): void => {
        setDrawerOpen(false);
        setEditing(null);
    };

    const confirmPending = (): void => {
        if (pending === null) {
            return;
        }

        const options = destructiveVisitOptions({
            setConfirming,
            setError: setConfirmError,
            onSuccess: () => setPending(null),
            fallbackError: t('projects.confirm.actionFailed'),
        });

        setConfirmError(null);
        setConfirming(true);

        if (pending.kind === 'rotate') {
            router.post(
                projectsRoutes.token.rotate.url(pending.project.id),
                {},
                options,
            );
        } else {
            router.delete(
                projectsRoutes.token.revoke.url(pending.project.id),
                options,
            );
        }
    };

    const definitions: FilterDefinition[] = [
        {
            key: 'project',
            type: 'multiSelect',
            label: t('fleet.project'),
            options: filterOptions.project,
        },
        ...(!projectGroup
            ? ([
                  {
                      key: 'group',
                      type: 'multiSelect',
                      label: t('fleet.eol.projectGroup'),
                      options: filterOptions.group,
                  },
              ] satisfies FilterDefinition[])
            : []),
        {
            key: 'severity',
            type: 'multiSelect',
            label: t('report.worstSeverity'),
            options: (
                ['critical', 'high', 'medium', 'low', 'info'] as const
            ).map((value) => ({
                value,
                label: t(`report.severity.${value}`),
            })),
        },
        {
            key: 'staleness',
            type: 'boolean',
            label: t('dashboard.kpi.stale'),
            queryValue: 'stale',
        },
    ];
    const filterValues = {
        project: filters.project,
        group: filters.group,
        severity: filters.severity,
        staleness: filters.staleness === 'stale',
    };
    const clearFilters = () => {
        setSearch('');
        visit({
            search: null,
            project: null,
            group: null,
            severity: null,
            staleness: null,
        });
    };
    const hasActiveFilters =
        search.trim() !== '' ||
        Object.values(filterValues).some((value) =>
            Array.isArray(value) ? value.length > 0 : value,
        );
    const isListEmpty = projects.data.length === 0;
    // Empty with no search: no record exists yet (first use), not a search that matched nothing.
    const isFirstUse = isListEmpty && !hasActiveFilters;
    // How to pin, once, while nothing is pinned (#294): the empty Pinned block in the sidebar
    // no longer explains it.
    const { sidebarProjects } = usePage().props;
    const shouldShowPinHint =
        !isListEmpty && sidebarProjects.pinned.length === 0;

    const columns: ColumnDef<ProjectRow>[] = [
        {
            accessorKey: 'name',
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t('projects.columns.project')}
                />
            ),
            meta: { cellClassName: 'max-w-[16rem]' },
            cell: ({ row }) => {
                const project = row.original;

                return (
                    <Link
                        href={projectsRoutes.show.url(project.slug)}
                        data-row-primary-action
                        className="block rounded-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        <div className="flex min-w-0 items-center gap-2">
                            <ProjectAvatar
                                slug={project.slug}
                                name={project.name}
                                logoUrl={project.logo_url}
                                size="sm"
                            />
                            <NameSlugCell
                                name={project.name}
                                slug={project.environment ?? project.slug}
                                badge={
                                    isMobile ? undefined : (
                                        <ProjectStateBadges project={project} />
                                    )
                                }
                            />
                        </div>
                    </Link>
                );
            },
        },
        {
            accessorKey: 'health',
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t('projects.columns.health')}
                />
            ),
            cell: ({ row }) => {
                const health = row.original.health ? (
                    <Badge variant={CHECK_STATUS_VARIANTS[row.original.health]}>
                        {t(`report.status.${row.original.health}`)}
                    </Badge>
                ) : (
                    <span className="text-sm text-muted-foreground">—</span>
                );

                // Keep the project name readable in the pinned column on phones.
                return isMobile ? (
                    <div className="flex items-center gap-1">
                        {health}
                        <ProjectStateBadges project={row.original} />
                    </div>
                ) : (
                    health
                );
            },
        },
        {
            accessorKey: 'open_findings',
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t('projects.columns.openFindings')}
                />
            ),
            cell: ({ row }) => {
                const openFindings = row.original.open_findings;

                return openFindings &&
                    Object.values(openFindings).some((count) => count > 0) ? (
                    <SeverityCounts counts={openFindings} />
                ) : (
                    <span className="text-sm text-muted-foreground">—</span>
                );
            },
        },
        {
            id: 'failed_checks',
            header: t('projects.columns.failedChecks'),
            cell: ({ row }) => {
                const checks = row.original.checks;

                return checks ? (
                    <span
                        className={cn(
                            'text-sm tabular-nums',
                            checks.failed > 0
                                ? 'font-medium text-destructive'
                                : 'text-muted-foreground',
                        )}
                        aria-label={t('projects.failedChecksLabel', checks)}
                    >
                        {t('projects.checksRatio', checks)}
                    </span>
                ) : (
                    <span className="text-sm text-muted-foreground">—</span>
                );
            },
        },
        {
            accessorKey: 'last_report_at',
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t('projects.lastReport')}
                />
            ),
            cell: ({ row }) => {
                const project = row.original;

                return (
                    <div className="flex items-center gap-1.5">
                        {project.last_report_at ? (
                            <Tooltip>
                                <TooltipTrigger asChild>
                                    <time
                                        dateTime={project.last_report_at}
                                        tabIndex={0}
                                        className="rounded-sm text-sm whitespace-nowrap tabular-nums focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        {relativeTime(
                                            project.last_report_at,
                                            i18n.language,
                                        )}
                                    </time>
                                </TooltipTrigger>
                                <TooltipContent>
                                    {dates.dateTime(project.last_report_at)}
                                </TooltipContent>
                            </Tooltip>
                        ) : (
                            <span className="text-sm text-muted-foreground">
                                {t('projects.never')}
                            </span>
                        )}
                        {project.is_stale ? (
                            <Badge variant="muted">{t('projects.stale')}</Badge>
                        ) : null}
                    </div>
                );
            },
        },
        {
            size: 76,
            id: 'actions',
            header: t('projects.actions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
                isRowClickIgnored: true,
            },
            cell: ({ row }) => (
                <ProjectRowActions
                    project={row.original}
                    canEdit={canEdit}
                    canDelete={canDelete}
                    onAction={(action) => {
                        if (action === 'edit') {
                            openDrawer(row.original);
                        } else if (action === 'delete') {
                            const projectId = row.original.id;
                            // The menu item will be removed. Give the shared dialog a stable opener.
                            window.requestAnimationFrame(() => {
                                document
                                    .getElementById(
                                        `project-${projectId}-actions`,
                                    )
                                    ?.focus();
                                router.delete(
                                    projectsRoutes.destroy.url(projectId),
                                    {
                                        onError: (errors) =>
                                            toast.error(
                                                Object.values(errors)[0] ??
                                                    t(
                                                        'projects.confirm.actionFailed',
                                                    ),
                                            ),
                                    },
                                );
                            });
                        } else {
                            setPending({ kind: action, project: row.original });
                        }
                    }}
                />
            ),
        } satisfies ColumnDef<ProjectRow>,
    ];

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                canCreate ? (
                    <Button type="button" onClick={() => openDrawer(null)}>
                        <Plus className="mr-1 size-4" />
                        {t('projects.newProject')}
                    </Button>
                ) : undefined
            }
        >
            <Head title={projectGroup?.name ?? t('projects.title')} />

            <Drawer
                direction="right"
                open={drawerOpen}
                onOpenChange={(open) =>
                    open ? setDrawerOpen(true) : closeDrawer()
                }
            >
                <PageLayout
                    description={
                        shouldShowPinHint ? t('projects.pinHint') : undefined
                    }
                    filters={
                        <FilterBar
                            isDisabled={isFirstUse}
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t('projects.searchPlaceholder')}
                            filters={definitions}
                            values={filterValues}
                            onValuesChange={(values) =>
                                visit(filterValuesToParams(definitions, values))
                            }
                            onClearAll={clearFilters}
                        />
                    }
                >
                    {isFirstUse ? (
                        <PageEmptyState
                            icon={FolderKanban}
                            title={t(
                                projectGroup
                                    ? 'projectGroups.emptyProjects'
                                    : 'emptyState.projects.title',
                            )}
                            description={t(
                                projectGroup
                                    ? 'projectGroups.emptyProjectsDescription'
                                    : 'emptyState.projects.description',
                            )}
                            action={
                                canCreate ? (
                                    <Button
                                        type="button"
                                        onClick={() => openDrawer(null)}
                                    >
                                        <Plus className="size-4" />
                                        {t('emptyState.projects.cta')}
                                    </Button>
                                ) : undefined
                            }
                        />
                    ) : isListEmpty ? (
                        <FilterBarNoResults onClearAll={clearFilters} />
                    ) : (
                        <DataTable
                            columns={columns}
                            data={projects.data}
                            getRowId={(project) => String(project.id)}
                            sort={{ id: sort, direction }}
                            onSortChange={changeSort}
                            pagination={projects}
                            columnPinning={{
                                left: ['name'],
                                right: ['actions'],
                            }}
                        />
                    )}
                </PageLayout>

                <ProjectFormDrawer
                    editing={editing}
                    open={drawerOpen}
                    readOnly={editing ? !canEdit : !canCreate}
                    canChangeVisibility={canChangeVisibility}
                    returnFocusTargetSelector={
                        editing ? `#project-${editing.id}-actions` : undefined
                    }
                    onCancel={closeDrawer}
                    onSuccess={closeDrawer}
                />
            </Drawer>

            <ConfirmDestructiveDialog
                open={pending !== null}
                onOpenChange={(open) => {
                    if (!open && !confirming) {
                        setPending(null);
                        setConfirmError(null);
                    }
                }}
                title={t(`projects.confirm.${pending?.kind ?? 'delete'}Title`, {
                    name: pending?.project.name ?? '',
                })}
                description={t(
                    `projects.confirm.${pending?.kind ?? 'delete'}Description`,
                )}
                confirmLabel={t(
                    `projects.confirm.${pending?.kind ?? 'delete'}Confirm`,
                )}
                returnFocusTargetSelector={
                    pending
                        ? `#project-${pending.project.id}-actions`
                        : undefined
                }
                confirming={confirming}
                error={confirmError}
                onConfirm={confirmPending}
            />

            <PushTokenDialog />
        </AppLayout>
    );
}

/**
 * What sets a project apart from an enabled, everyone-visible one with a push token: disabled,
 * the system project, admins only, no token. Next to the name, so the list needs no status
 * column.
 */
function ProjectStateBadges({ project }: { project: ProjectRow }) {
    const { t } = useTranslation();

    return (
        <>
            {project.is_enabled ? null : (
                <Badge variant="muted">{t('projects.disabled')}</Badge>
            )}
            {project.is_system ? (
                <Badge variant="info">{t('projects.system')}</Badge>
            ) : null}
            {project.visibility === 'admins' ? (
                <Badge variant="outline">
                    {t('projects.visibility.admins')}
                </Badge>
            ) : null}
            {project.has_push_token || project.is_system ? null : (
                <Badge variant="warning">{t('projects.noToken')}</Badge>
            )}
        </>
    );
}
