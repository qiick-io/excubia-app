import { Ellipsis, KeyRound, Pencil, ShieldOff, Trash2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { DataTableRowActions } from '@/components/admin/data-table';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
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
 * Keep the pin and management controls in the last column. On phones the
 * management menu leaves room for the pinned project name and for touch targets.
 */
export function ProjectRowActions({
    project,
    canEdit,
    canDelete,
    isMobile,
    onAction,
}: {
    project: ProjectRow;
    canEdit: boolean;
    canDelete: boolean;
    isMobile: boolean;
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
            {isMobile
                ? availableActions.length > 0 && (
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
                  )
                : availableActions.map((action) => (
                      <HeaderIconButton
                          key={action.kind}
                          type="button"
                          size="icon-sm"
                          className={
                              action.kind === 'delete'
                                  ? 'text-destructive hover:text-destructive'
                                  : undefined
                          }
                          id={`project-${project.id}-${action.kind}`}
                          label={action.label}
                          onClick={() => onAction(action.kind)}
                      >
                          <action.icon
                              aria-hidden="true"
                              className="size-3.5"
                          />
                      </HeaderIconButton>
                  ))}
        </DataTableRowActions>
    );
}
