import { router } from '@inertiajs/react';
import {
    type Dispatch,
    type ReactElement,
    type SetStateAction,
    useState,
} from 'react';
import type { useTranslation } from 'react-i18next';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { destructiveVisitOptions } from '@/lib/destructive-visit-options';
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
    const [softDeleteError, setSoftDeleteError] = useState<string | null>(null);
    const [forceDeleteError, setForceDeleteError] = useState<string | null>(
        null,
    );

    return (
        <>
            <ConfirmDestructiveDialog
                open={pendingDeleteGroup !== null}
                onOpenChange={(open) => {
                    if (!open && !deleting) {
                        setPendingDeleteGroup(null);
                        setSoftDeleteError(null);
                    }
                }}
                title={t('groups.confirm.deleteTitle', {
                    name: pendingDeleteGroup?.name ?? '',
                })}
                description={t('groups.confirm.deleteDescription')}
                confirming={deleting}
                error={softDeleteError}
                onConfirm={() => {
                    if (pendingDeleteGroup === null) {
                        return;
                    }

                    setSoftDeleteError(null);
                    setDeleting(true);
                    router.delete(
                        groupsRoutes.destroy.url(pendingDeleteGroup.public_id),
                        destructiveVisitOptions({
                            setConfirming: setDeleting,
                            setError: setSoftDeleteError,
                            onSuccess: () => setPendingDeleteGroup(null),
                            fallbackError: t('groups.confirm.actionFailed'),
                        }),
                    );
                }}
            />

            <ConfirmDestructiveDialog
                open={pendingForceDeleteGroup !== null}
                onOpenChange={(open) => {
                    if (!open && !deleting) {
                        setPendingForceDeleteGroup(null);
                        setForceDeleteError(null);
                    }
                }}
                title={t('groups.confirm.forceDeleteTitle', {
                    name: pendingForceDeleteGroup?.name ?? '',
                })}
                description={t('groups.confirm.forceDeleteDescription')}
                confirmLabel={t('groups.actions.forceDelete')}
                typedConfirmation={pendingForceDeleteGroup?.name}
                confirming={deleting}
                error={forceDeleteError}
                onConfirm={() => {
                    if (pendingForceDeleteGroup === null) {
                        return;
                    }

                    setForceDeleteError(null);
                    setDeleting(true);
                    router.delete(
                        groupsRoutes.forceDestroy.url(
                            pendingForceDeleteGroup.public_id,
                        ),
                        {
                            // Client already required an exact typed match.
                            data: {
                                confirmation: pendingForceDeleteGroup.name,
                            },
                            ...destructiveVisitOptions({
                                setConfirming: setDeleting,
                                setError: setForceDeleteError,
                                onSuccess: () =>
                                    setPendingForceDeleteGroup(null),
                                fallbackError: t(
                                    'groups.confirm.actionFailed',
                                ),
                            }),
                        },
                    );
                }}
            />
        </>
    );
}
