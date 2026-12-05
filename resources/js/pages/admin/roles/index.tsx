import { Head, Link, router } from '@inertiajs/react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTableRowActions } from '@/components/admin/data-table';
import { RolesPage } from '@/components/admin/roles-page';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { Button } from '@/components/ui/button';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import { roleLabel } from '@/lib/role-label';
import { edit as editProfile } from '@/routes/profile';
import rolesRoutes from '@/routes/roles';
import type { AdminRoleRow, BreadcrumbItem, Paginated } from '@/types';

/**
 * Admin roles list via the shared `@qiick/roles-page` item. Built-in roles
 * (RoleEnum) open read-only and cannot be deleted; product policy supplies actions.
 */
export default function AdminRolesIndex({
    roles: rolesProp,
}: {
    roles: LaravelPaginated<AdminRoleRow> | Paginated<AdminRoleRow>;
}) {
    const { t } = useTranslation();
    const { can } = useCan();
    const roles = normalizePaginated(rolesProp);
    const rows = roles.data;
    const [pendingRoleId, setPendingRoleId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);

    const pendingRole = rows.find((role) => role.id === pendingRoleId);

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            {
                title: t('settingsNavigation.title'),
                href: editProfile(),
            },
            {
                title: t('settingsNavigation.items.roles'),
                href: rolesRoutes.index.url(),
            },
        ],
        [t],
    );

    const roleRows = rows.map((role) => ({
        id: String(role.id),
        name: roleLabel(t, role.name),
        permissionsCount: role.permissions_count ?? 0,
        isSystem: role.is_built_in,
    }));

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                can(PermissionEnum.CanCreateRoles) ? (
                    <Button asChild>
                        <Link href={rolesRoutes.create.url()}>
                            <Plus className="mr-1 size-4" />
                            {t('roles.actions.newRole')}
                        </Link>
                    </Button>
                ) : undefined
            }
        >
            <Head title={t('settingsNavigation.items.roles')} />

            <SettingsLayout wide>
                <RolesPage
                    roles={roleRows}
                    toolbar={null}
                    pagination={roles}
                    rowActions={(role) => {
                        const numericId = Number(role.id);
                        const source = rows.find((row) => row.id === numericId);

                        return (
                            <DataTableRowActions label={t('rolesPage.actions')}>
                                <HeaderIconButton
                                    size="icon-sm"
                                    label={t('roles.actions.edit')}
                                    asChild
                                >
                                    <Link
                                        href={rolesRoutes.edit.url(numericId)}
                                    >
                                        <Pencil className="size-3.5" />
                                    </Link>
                                </HeaderIconButton>
                                {source?.can_edit ? (
                                    <HeaderIconButton
                                        type="button"
                                        size="icon-sm"
                                        className="text-destructive hover:text-destructive"
                                        label={t('roles.actions.delete')}
                                        onClick={() =>
                                            setPendingRoleId(numericId)
                                        }
                                    >
                                        <Trash2 className="size-3.5" />
                                    </HeaderIconButton>
                                ) : null}
                            </DataTableRowActions>
                        );
                    }}
                />
            </SettingsLayout>

            <ConfirmDestructiveDialog
                open={pendingRoleId !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPendingRoleId(null);
                    }
                }}
                title={
                    pendingRole
                        ? t('roles.deleteTitle', { name: pendingRole.name })
                        : t('roles.deleteFallback')
                }
                description={t('roles.deleteDescription')}
                confirming={deleting}
                onConfirm={() => {
                    if (pendingRoleId === null) {
                        return;
                    }

                    setDeleting(true);
                    router.delete(rolesRoutes.destroy.url(pendingRoleId), {
                        preserveScroll: true,
                        onFinish: () => setDeleting(false),
                        onSuccess: () => setPendingRoleId(null),
                        onError: () => setPendingRoleId(null),
                    });
                }}
            />
        </AppLayout>
    );
}
