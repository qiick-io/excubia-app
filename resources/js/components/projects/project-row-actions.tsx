import { Ellipsis, KeyRound, Pencil, ShieldOff, Trash2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { DataTableRowActions } from '@/components/admin/data-table';
import { ProjectPinButton } from '@/components/project-pin-button';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import type { ProjectRow } from '@/types';

export type ProjectRowAction = 'edit' | 'rotate' | 'revoke' | 'delete';

/**
 * The pin stays visible and the row menu contains Edit and other project commands.
 */
export function ProjectRowActions({
    project,
    canEdit,
    canDelete,
    onAction,
}: {
    project: ProjectRow;
    canEdit: boolean;
    canDelete: boolean;
    onAction: (action: ProjectRowAction) => void;
}) {
    const { t } = useTranslation();
    const actions = [
        {
            kind: 'edit',
            label: t('projects.editProject'),
            icon: Pencil,
            canUse: canEdit,
        },
        {
            kind: 'rotate',
            label: t('projects.token.rotate'),
            icon: KeyRound,
            canUse: canEdit && !project.is_system,
        },
        {
            kind: 'revoke',
            label: t('projects.token.revoke'),
            icon: ShieldOff,
            canUse: canEdit && !project.is_system && project.has_push_token,
        },
        {
            kind: 'delete',
            label: t('common.delete'),
            icon: Trash2,
            canUse: canDelete && !project.is_system,
        },
    ] as const;
    const availableActions = actions.filter((action) => action.canUse);
    const label = t('projects.rowActions', { name: project.name });

    return (
        <DataTableRowActions
            label={label}
            className="gap-1 [&>button]:min-h-[24px] [&>button]:min-w-[24px]"
        >
            <ProjectPinButton project={project} />
            {availableActions.length > 0 && (
                <DropdownMenu modal={false}>
                    <DropdownMenuTrigger asChild>
                        <Button
                            type="button"
                            id={`project-${project.id}-actions`}
                            variant="ghost"
                            size="icon"
                            aria-label={label}
                        >
                            <Ellipsis aria-hidden="true" />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        {availableActions.map((action) => (
                            <DropdownMenuItem
                                key={action.kind}
                                variant={
                                    action.kind === 'delete'
                                        ? 'destructive'
                                        : 'default'
                                }
                                onSelect={() => onAction(action.kind)}
                            >
                                <action.icon aria-hidden="true" />
                                {action.label}
                            </DropdownMenuItem>
                        ))}
                    </DropdownMenuContent>
                </DropdownMenu>
            )}
        </DataTableRowActions>
    );
}
