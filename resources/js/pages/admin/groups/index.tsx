import type { ColumnDef } from '@tanstack/react-table';
import { Head, router } from '@inertiajs/react';
import { Plus, RotateCcw, Trash2 } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useDateFormat } from '@/lib/date-format';
import { DataTable, DataTableRowActions } from '@/components/admin/data-table';
import type { DataTableSort } from '@/components/admin/data-table';
import { DataTableColumnHeader } from '@/components/admin/data-table-column-header';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { GroupFormDrawer } from '@/components/admin/group-form-drawer';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { NameSlugCell } from '@/components/admin/name-slug-cell';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Drawer } from '@/components/ui/drawer';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useDrawerDeepLink } from '@/hooks/use-drawer-deep-link';
import AppLayout from '@/layouts/app-layout';
import { listPerPageQuery } from '@/lib/list-per-page';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import { toast } from '@/lib/toast';
import groupsRoutes from '@/routes/groups';
import type {
    AdminGroupRow,
    AdminRoleRef,
    BreadcrumbItem,
    Paginated,
} from '@/types';
import { roleLabel } from '@/lib/role-label';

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
 * The table columns for the groups list. Extracted into its own function so the page component
 * stays under the per-function line limit (#615).
 */
function groupColumns({
    t,
    dates,
    isTrashed,
    setPendingDeleteGroup,
    setPendingForceDeleteGroup,
    onRestore,
}: {
    t: ReturnType<typeof useTranslation>['t'];
    dates: ReturnType<typeof useDateFormat>;
    isTrashed: boolean;
    setPendingDeleteGroup: (group: AdminGroupRow | null) => void;
    setPendingForceDeleteGroup: (group: AdminGroupRow | null) => void;
    onRestore: (group: AdminGroupRow) => void;
}): ColumnDef<AdminGroupRow>[] {
    return [
        {
            accessorKey: 'name',
            enableSorting: true,
            meta: { cellClassName: 'max-w-[16rem]' },
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t('groups.columns.name')}
                />
            ),
            cell: ({ row }) => (
                <NameSlugCell
                    name={row.original.name}
                    slug={row.original.slug}
                />
            ),
        },
        {
            id: 'roles',
            header: t('groups.columns.roles'),
            cell: ({ row }) => (
                <div className="flex flex-wrap gap-1">
                    {row.original.roles.map((role) => (
                        <Badge key={role.id} variant="secondary">
                            {roleLabel(t, role.name)}
                        </Badge>
                    ))}
                </div>
            ),
        },
        {
            id: 'members',
            header: t('groups.columns.members'),
            meta: {
                headerClassName: 'text-right',
                cellClassName: 'text-right tabular-nums',
            },
            cell: ({ row }) => row.original.users_count ?? '—',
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
                    title={t('groups.columns.created')}
                />
            ),
            cell: ({ row }) => <>{dates.date(row.original.created_at)}</>,
        },
        {
            size: 72,
            id: 'actions',
            header: t('groups.columns.actions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
                isRowClickIgnored: true,
            },
            cell: ({ row }) => {
                if (isTrashed) {
                    return (
                        <DataTableRowActions
                            label={t('groups.columns.actions')}
                        >
                            {row.original.can_restore ? (
                                <HeaderIconButton
                                    type="button"
                                    size="icon-sm"
                                    label={t('groups.actions.restore')}
                                    onClick={() => onRestore(row.original)}
                                >
                                    <RotateCcw className="size-3.5" />
                                </HeaderIconButton>
                            ) : null}
                            {row.original.can_force_delete ? (
                                <HeaderIconButton
                                    type="button"
                                    size="icon-sm"
                                    className="text-destructive hover:text-destructive"
                                    label={t('groups.actions.forceDelete')}
                                    onClick={() =>
                                        setPendingForceDeleteGroup(row.original)
                                    }
                                >
                                    <Trash2 className="size-3.5" />
                                </HeaderIconButton>
                            ) : null}
                        </DataTableRowActions>
                    );
                }

                return row.original.can_update ? (
                    <DataTableRowActions label={t('groups.columns.actions')}>
                        <HeaderIconButton
                            type="button"
                            size="icon-sm"
                            className="text-destructive hover:text-destructive"
                            label={t('common.delete')}
                            onClick={() => setPendingDeleteGroup(row.original)}
                        >
                            <Trash2 className="size-3.5" />
                        </HeaderIconButton>
                    </DataTableRowActions>
                ) : null;
            },
        },
    ];
}

type Filters = {
    search?: string;
    sort?: GroupSortField;
    direction?: GroupSortDirection;
    trashed?: boolean;
};

/**
 * Admin groups list with search, sort, pagination and a create/edit drawer.
 */
export default function AdminGroupsIndex({
    groups: groupsProp,
    filters = {},
    roles,
    projectGroups = [],
    canChangeProjectScope = false,
}: {
    groups: LaravelPaginated<AdminGroupRow> | Paginated<AdminGroupRow>;
    filters?: Filters;
    roles: AdminRoleRef[];
    /** Project groups a group may be scoped to (#253). */
    projectGroups?: { id: number; name: string }[];
    canChangeProjectScope?: boolean;
}) {
    const groups = normalizePaginated(groupsProp);
    const { t } = useTranslation();
    const dates = useDateFormat();

    const { can } = useCan();
    const [search, setSearch] = useState(filters.search ?? '');
    const [isTrashed, setIsTrashed] = useState(filters.trashed === true);
    const isListEmpty = groups.data.length === 0;
    // First use: no group exists yet, so no control can change the empty result. The bar stays
    // (it never disappears) and every control is aria-disabled above the onboarding empty state.
    const isFirstUse = isListEmpty && search === '' && !isTrashed;
    const [sort, setSort] = useState<GroupSortField>(filters.sort ?? 'name');
    const [direction, setDirection] = useState<GroupSortDirection>(
        filters.direction ?? 'asc',
    );
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [editing, setEditing] = useState<AdminGroupRow | null>(null);
    const [pendingDeleteGroup, setPendingDeleteGroup] =
        useState<AdminGroupRow | null>(null);
    const [pendingForceDeleteGroup, setPendingForceDeleteGroup] =
        useState<AdminGroupRow | null>(null);
    const [deleting, setDeleting] = useState(false);

    const deepLink = useDrawerDeepLink({
        onEdit: (id) => {
            const row = groups.data.find((group) => String(group.id) === id);

            if (!row?.can_update) {
                return;
            }

            setEditing(row);
            setDrawerOpen(true);
        },
        onNew: () => {
            if (!can(PermissionEnum.CanCreateGroups)) {
                return;
            }

            setEditing(null);
            setDrawerOpen(true);
        },
    });

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [{ title: t('groups.title'), href: groupsRoutes.index.url() }],
        [t],
    );

    const visit = useCallback(
        (overrides: Partial<Filters> = {}) => {
            const nextSearch =
                overrides.search !== undefined ? overrides.search : search;
            const nextSort = overrides.sort ?? sort;
            const nextDirection = overrides.direction ?? direction;
            const nextTrashed =
                overrides.trashed !== undefined ? overrides.trashed : isTrashed;

            router.get(
                groupsRoutes.index.url({
                    query: {
                        search: nextSearch || undefined,
                        sort: nextSort,
                        direction: nextDirection,
                        trashed: nextTrashed ? 1 : undefined,
                        per_page: listPerPageQuery(groups.per_page),
                    },
                }),
                {},
                { preserveState: true, preserveScroll: true },
            );
        },
        [direction, groups.per_page, isTrashed, search, sort],
    );

    useEffect(() => {
        setSearch(filters.search ?? '');
        setSort(filters.sort ?? 'name');
        setDirection(filters.direction ?? 'asc');
        setIsTrashed(filters.trashed === true);
    }, [filters.search, filters.sort, filters.direction, filters.trashed]);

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

    const openEdit = (group: AdminGroupRow): void => {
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

    const trashFilters: FilterDefinition[] = [
        {
            key: 'trashed',
            label: t('groups.status.trashed'),
            type: 'boolean',
        },
    ];

    const columns = groupColumns({
        t,
        dates,
        isTrashed,
        setPendingDeleteGroup,
        setPendingForceDeleteGroup,
        onRestore: (group) => {
            router.post(
                groupsRoutes.restore.url(group.public_id),
                {},
                {
                    preserveScroll: true,
                    onError: (errors) => {
                        toast.error(Object.values(errors)[0]);
                    },
                },
            );
        },
    });

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                can(PermissionEnum.CanCreateGroups) && !isTrashed ? (
                    <Button type="button" onClick={openCreate}>
                        <Plus className="mr-1 size-4" />
                        {t('groups.newGroup')}
                    </Button>
                ) : undefined
            }
        >
            <Head title={t('groups.title')} />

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
                            searchPlaceholder={t('groups.searchPlaceholder')}
                            filters={trashFilters}
                            values={{ trashed: isTrashed || undefined }}
                            onValuesChange={(next: FilterValues) => {
                                const nextTrashed = next.trashed === true;
                                setIsTrashed(nextTrashed);
                                visit({ trashed: nextTrashed });
                            }}
                        />
                    }
                >
                    {isFirstUse ? (
                        <PageEmptyState
                            icon={Plus}
                            title={t('groups.empty')}
                            description={t('groups.emptyDescription')}
                            action={
                                <Button type="button" onClick={openCreate}>
                                    <Plus className="size-4" />
                                    {t('groups.newGroup')}
                                </Button>
                            }
                        />
                    ) : isListEmpty && isTrashed ? (
                        <PageEmptyState
                            icon={Trash2}
                            title={t('groups.emptyTrash')}
                            description={t('groups.emptyTrashDescription')}
                        />
                    ) : isListEmpty ? (
                        <FilterBarNoResults
                            onClearAll={() => {
                                setSearch('');
                                setIsTrashed(false);
                                visit({ search: '', trashed: false });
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
                            onRowClick={isTrashed ? undefined : openEdit}
                            getRowProps={(group) => ({
                                className:
                                    !isTrashed && group.can_update
                                        ? 'cursor-pointer'
                                        : undefined,
                            })}
                        />
                    )}
                </PageLayout>

                <GroupFormDrawer
                    editing={editing}
                    roles={roles}
                    projectGroups={projectGroups}
                    canChangeProjectScope={canChangeProjectScope}
                    open={drawerOpen}
                    readOnly={
                        editing
                            ? !editing.can_update
                            : !can(PermissionEnum.CanCreateGroups)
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
                title={t('groups.confirm.deleteTitle', {
                    name: pendingDeleteGroup?.name ?? '',
                })}
                description={t('groups.confirm.deleteDescription')}
                confirming={deleting}
                onConfirm={() => {
                    if (pendingDeleteGroup === null) {
                        return;
                    }

                    setDeleting(true);
                    router.delete(
                        groupsRoutes.destroy.url(pendingDeleteGroup.public_id),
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

            <ConfirmDestructiveDialog
                open={pendingForceDeleteGroup !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPendingForceDeleteGroup(null);
                    }
                }}
                title={t('groups.confirm.forceDeleteTitle', {
                    name: pendingForceDeleteGroup?.name ?? '',
                })}
                description={t('groups.confirm.forceDeleteDescription')}
                confirmLabel={t('groups.actions.forceDelete')}
                confirming={deleting}
                onConfirm={() => {
                    if (pendingForceDeleteGroup === null) {
                        return;
                    }

                    setDeleting(true);
                    router.delete(
                        groupsRoutes.forceDestroy.url(
                            pendingForceDeleteGroup.public_id,
                        ),
                        {
                            preserveScroll: true,
                            onFinish: () => setDeleting(false),
                            onSuccess: () => setPendingForceDeleteGroup(null),
                            onError: (errors) => {
                                setPendingForceDeleteGroup(null);
                                toast.error(Object.values(errors)[0]);
                            },
                        },
                    );
                }}
            />
        </AppLayout>
    );
}
