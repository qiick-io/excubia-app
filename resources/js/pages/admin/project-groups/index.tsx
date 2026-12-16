import type { ColumnDef } from '@tanstack/react-table';
import { Head, Link, router } from '@inertiajs/react';
import { Ellipsis, Pencil, Plus, Trash2 } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useDateFormat } from '@/lib/date-format';
import { DataTable, DataTableRowActions } from '@/components/admin/data-table';
import type { DataTableSort } from '@/components/admin/data-table';
import { DataTableColumnHeader } from '@/components/admin/data-table-column-header';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { ProjectGroupFormDrawer } from '@/components/admin/project-group-form-drawer';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { NameSlugCell } from '@/components/admin/name-slug-cell';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Drawer } from '@/components/ui/drawer';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useDrawerDeepLink } from '@/hooks/use-drawer-deep-link';
import AppLayout from '@/layouts/app-layout';
import { listPerPageQuery } from '@/lib/list-per-page';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import { toast } from '@/lib/toast';
import projectGroupsRoutes from '@/routes/project-groups';
import type { AdminProjectGroupRow, BreadcrumbItem, Paginated } from '@/types';

type GroupSortField = 'name' | 'created_at' | 'updated_at';
type GroupSortDirection = 'asc' | 'desc';

const GROUP_SORT_FIELDS: GroupSortField[] = [
    'name',
    'created_at',
    'updated_at',
];

function isGroupSortField(value: string): value is GroupSortField {
    return (GROUP_SORT_FIELDS as string[]).includes(value);
}

/**
 * The table columns for the project groups list. Extracted into its own function so the page
 * component stays under the per-function line limit (#615).
 */
function projectGroupColumns({
    t,
    dates,
    canViewProjects,
    openEdit,
    setPendingDeleteGroup,
}: {
    t: ReturnType<typeof useTranslation>['t'];
    dates: ReturnType<typeof useDateFormat>;
    canViewProjects: boolean;
    openEdit: (group: AdminProjectGroupRow) => void;
    setPendingDeleteGroup: (group: AdminProjectGroupRow | null) => void;
}): ColumnDef<AdminProjectGroupRow>[] {
    return [
        {
            accessorKey: 'name',
            enableSorting: true,
            meta: { cellClassName: 'max-w-[16rem]' },
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t('projectGroups.columns.name')}
                />
            ),
            cell: ({ row }) => {
                const name = (
                    <NameSlugCell
                        name={row.original.name}
                        slug={row.original.slug}
                    />
                );

                return canViewProjects ? (
                    <Link
                        href={projectGroupsRoutes.projects.index.url(
                            row.original.public_id,
                        )}
                        data-row-primary-action
                        className="block rounded-sm focus-visible:outline-2 focus-visible:outline-ring"
                    >
                        {name}
                    </Link>
                ) : (
                    name
                );
            },
        },
        {
            id: 'projects',
            header: t('projectGroups.columns.projects'),
            cell: ({ row }) => (
                <div className="flex flex-wrap gap-1">
                    {row.original.projects.map((project) => (
                        <Badge key={project.id} variant="secondary">
                            {project.name}
                        </Badge>
                    ))}
                </div>
            ),
        },
        {
            // Sorting lives in the headers (app-ui#325): the date sort that the sort select used
            // to offer stays reachable here.
            accessorKey: 'created_at',
            enableSorting: true,
            meta: {
                headerClassName: 'text-right',
                cellClassName:
                    'text-right text-xs text-muted-foreground tabular-nums',
            },
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t('projectGroups.columns.created')}
                />
            ),
            cell: ({ row }) => <>{dates.date(row.original.created_at)}</>,
        },
        {
            size: 72,
            id: 'actions',
            header: t('projectGroups.columns.actions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
                isRowClickIgnored: true,
            },
            cell: ({ row }) =>
                row.original.can_update || row.original.can_delete ? (
                    <DataTableRowActions
                        label={t('projectGroups.columns.actions')}
                    >
                        <DropdownMenu modal={false}>
                            <DropdownMenuTrigger asChild>
                                <HeaderIconButton
                                    type="button"
                                    size="icon-sm"
                                    label={t('a11y.moreActions')}
                                >
                                    <Ellipsis aria-hidden="true" />
                                </HeaderIconButton>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                {row.original.can_update ? (
                                    <DropdownMenuItem
                                        onSelect={() => openEdit(row.original)}
                                    >
                                        <Pencil aria-hidden="true" />
                                        {t('common.edit')}
                                    </DropdownMenuItem>
                                ) : null}
                                {row.original.can_delete ? (
                                    <DropdownMenuItem
                                        variant="destructive"
                                        onSelect={() =>
                                            setPendingDeleteGroup(row.original)
                                        }
                                    >
                                        <Trash2 aria-hidden="true" />
                                        {t('common.delete')}
                                    </DropdownMenuItem>
                                ) : null}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </DataTableRowActions>
                ) : null,
        },
    ];
}

type Filters = {
    search?: string;
    sort?: GroupSortField;
    direction?: GroupSortDirection;
};

/**
 * Project groups list (#252) with search, sort, pagination and a create/edit drawer. Each group
 * shows only the projects the current user can see.
 */
export default function AdminProjectGroupsIndex({
    projectGroups: groupsProp,
    filters = {},
}: {
    projectGroups:
        | LaravelPaginated<AdminProjectGroupRow>
        | Paginated<AdminProjectGroupRow>;
    filters?: Filters;
}) {
    const groups = normalizePaginated(groupsProp);
    const { t } = useTranslation();
    const dates = useDateFormat();

    const { can } = useCan();
    const [search, setSearch] = useState(filters.search ?? '');
    const isListEmpty = groups.data.length === 0;
    // First use: no project group exists yet, so no control can change the empty result. The bar
    // stays (it never disappears) and every control is aria-disabled above the onboarding empty
    // state.
    const isFirstUse = isListEmpty && search === '';
    const [sort, setSort] = useState<GroupSortField>(filters.sort ?? 'name');
    const [direction, setDirection] = useState<GroupSortDirection>(
        filters.direction ?? 'asc',
    );
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [editing, setEditing] = useState<AdminProjectGroupRow | null>(null);
    const [pendingDeleteGroup, setPendingDeleteGroup] =
        useState<AdminProjectGroupRow | null>(null);
    const [deleting, setDeleting] = useState(false);

    const deepLink = useDrawerDeepLink({
        onEdit: (id) => {
            const row = groups.data.find(
                (projectGroup) => String(projectGroup.id) === id,
            );

            if (!row?.can_update) {
                return;
            }

            setEditing(row);
            setDrawerOpen(true);
        },
        onNew: () => {
            if (!can(PermissionEnum.CanCreateProjectGroups)) {
                return;
            }

            setEditing(null);
            setDrawerOpen(true);
        },
    });

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            {
                title: t('projectGroups.title'),
                href: projectGroupsRoutes.index.url(),
            },
        ],
        [t],
    );

    const visit = useCallback(
        (overrides: Partial<Filters> = {}) => {
            const nextSearch =
                overrides.search !== undefined ? overrides.search : search;
            const nextSort = overrides.sort ?? sort;
            const nextDirection = overrides.direction ?? direction;

            router.get(
                projectGroupsRoutes.index.url({
                    query: {
                        search: nextSearch || undefined,
                        sort: nextSort,
                        direction: nextDirection,
                        per_page: listPerPageQuery(groups.per_page),
                    },
                }),
                {},
                { preserveState: true, preserveScroll: true },
            );
        },
        [direction, groups.per_page, search, sort],
    );

    useEffect(() => {
        setSearch(filters.search ?? '');
        setSort(filters.sort ?? 'name');
        setDirection(filters.direction ?? 'asc');
    }, [filters.search, filters.sort, filters.direction]);

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visit({ search: value || undefined });
        },
        [visit],
    );

    useDebouncedServerSearch(search, filters.search ?? '', onDebouncedSearch);

    const openCreate = (): void => {
        setEditing(null);
        setDrawerOpen(true);
        deepLink.syncNew();
    };

    const openEdit = (group: AdminProjectGroupRow): void => {
        if (!group.can_update) {
            return;
        }

        setEditing(group);
        setDrawerOpen(true);
        deepLink.syncEdit(group.id);
    };

    const handleDrawerOpenChange = (open: boolean): void => {
        if (open) {
            setDrawerOpen(true);

            return;
        }

        setDrawerOpen(false);
        setEditing(null);
        deepLink.syncClosed();
    };

    const changeSort = (nextSort: DataTableSort): void => {
        if (!isGroupSortField(nextSort.id)) {
            return;
        }

        setSort(nextSort.id);
        setDirection(nextSort.direction);
        visit({ sort: nextSort.id, direction: nextSort.direction });
    };

    const columns = projectGroupColumns({
        t,
        dates,
        canViewProjects: can(PermissionEnum.CanShowProjects),
        openEdit,
        setPendingDeleteGroup,
    });

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                can(PermissionEnum.CanCreateProjectGroups) ? (
                    <Button type="button" onClick={openCreate}>
                        <Plus className="mr-1 size-4" />
                        {t('projectGroups.newGroup')}
                    </Button>
                ) : undefined
            }
        >
            <Head title={t('projectGroups.title')} />

            <Drawer
                direction="right"
                open={drawerOpen}
                onOpenChange={handleDrawerOpenChange}
            >
                <PageLayout
                    filters={
                        <FilterBar
                            isDisabled={isFirstUse}
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t(
                                'projectGroups.searchPlaceholder',
                            )}
                        />
                    }
                >
                    {isFirstUse ? (
                        <PageEmptyState
                            icon={Plus}
                            title={t('projectGroups.empty')}
                            description={t('projectGroups.emptyDescription')}
                            action={
                                <Button type="button" onClick={openCreate}>
                                    <Plus className="size-4" />
                                    {t('projectGroups.newGroup')}
                                </Button>
                            }
                        />
                    ) : isListEmpty ? (
                        <FilterBarNoResults
                            onClearAll={() => {
                                setSearch('');
                                visit({ search: '' });
                            }}
                        />
                    ) : (
                        <DataTable
                            columns={columns}
                            data={groups.data}
                            getRowId={(group) => String(group.id)}
                            sort={{ id: sort, direction }}
                            onSortChange={changeSort}
                            pagination={groups}
                            columnPinning={{
                                left: ['name'],
                                right: ['actions'],
                            }}
                        />
                    )}
                </PageLayout>

                <ProjectGroupFormDrawer
                    editing={editing}
                    open={drawerOpen}
                    readOnly={
                        editing
                            ? !editing.can_update
                            : !can(PermissionEnum.CanCreateProjectGroups)
                    }
                    onCancel={() => handleDrawerOpenChange(false)}
                    onSuccess={() => {
                        setDrawerOpen(false);
                        setEditing(null);
                        deepLink.syncClosed();
                    }}
                />
            </Drawer>

            <ConfirmDestructiveDialog
                open={pendingDeleteGroup !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPendingDeleteGroup(null);
                    }
                }}
                title={t('projectGroups.confirm.deleteTitle', {
                    name: pendingDeleteGroup?.name ?? '',
                })}
                description={t('projectGroups.confirm.deleteDescription')}
                confirming={deleting}
                onConfirm={() => {
                    if (pendingDeleteGroup === null) {
                        return;
                    }

                    setDeleting(true);
                    router.delete(
                        projectGroupsRoutes.destroy.url(pendingDeleteGroup.id),
                        {
                            preserveScroll: true,
                            onFinish: () => setDeleting(false),
                            onSuccess: () => setPendingDeleteGroup(null),
                            onError: (errors) => {
                                setPendingDeleteGroup(null);
                                toast.error(Object.values(errors)[0]);
                            },
                        },
                    );
                }}
            />
        </AppLayout>
    );
}
