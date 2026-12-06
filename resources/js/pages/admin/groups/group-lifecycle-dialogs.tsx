import { router } from '@inertiajs/react';
import type { Dispatch, ReactElement, SetStateAction } from 'react';
import type { useTranslation } from 'react-i18next';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { toast } from '@/lib/toast';
import groupsRoutes from '@/routes/groups';
import type { AdminGroupRow } from '@/types';

type Translate = ReturnType<typeof useTranslation>['t'];

/**
 * Soft-delete and force-delete confirmations for the groups list (#669).
 * Extracted so the page component stays under the per-function line limit.
 */
export function GroupLifecycleDialogs({
    t,
    pendingDeleteGroup,
    setPendingDeleteGroup,
    pendingForceDeleteGroup,
    setPendingForceDeleteGroup,
    deleting,
    setDeleting,
}: {
    t: Translate;
    pendingDeleteGroup: AdminGroupRow | null;
    setPendingDeleteGroup: Dispatch<SetStateAction<AdminGroupRow | null>>;
    pendingForceDeleteGroup: AdminGroupRow | null;
    setPendingForceDeleteGroup: Dispatch<SetStateAction<AdminGroupRow | null>>;
    deleting: boolean;
    setDeleting: Dispatch<SetStateAction<boolean>>;
}): ReactElement {
    return (
        <>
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
                typedConfirmation={pendingForceDeleteGroup?.name}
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
        </>
    );
}
