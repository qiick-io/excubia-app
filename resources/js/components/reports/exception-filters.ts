import { UserX } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { AssigneeOption } from '@/components/reports/assignee-select';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import type { ExceptionGroupRow } from '@/types';

/** The statuses of the status filter; `open` is the inbox's default and has no parameter. */
const STATUSES = ['open', 'resolved', 'ignored', 'all'] as const;

/** Where a group was thrown, as `ExceptionInboxQueryRequest::CONTEXT_KINDS`. */
const CONTEXT_KINDS = ['request', 'job', 'command', 'unknown'] as const;

/** The inbox filters the server read from the query (`ExceptionInboxData::filters()`). */
export type ExceptionInboxFilters = {
    status: ExceptionGroupRow['status'] | 'all';
    isMine: boolean;
    assignees: string[];
    isNewOnly: boolean;
    environments: string[];
    where: string[];
};

/**
 * The filters of the exceptions inbox in the app-ui filter bar (`docs/list-page.md`, "Filter
 * bar"): status (Open by default), assignee, environment, where it was thrown, assigned to me
 * and new in 24 hours. The query parameters are the ones `ExceptionInboxQueryRequest` reads,
 * and the values come from the server's normalized filters, never from the raw address.
 *
 * @param assignees - Who a group may be assigned to; the rows' own assignees are added so someone
 *     who lost access can still be filtered on.
 */
export function useExceptionFilters({
    filters,
    assignees,
    rowAssignees,
    environments,
}: {
    filters: ExceptionInboxFilters;
    assignees: AssigneeOption[];
    rowAssignees: (AssigneeOption | null)[];
    environments: string[];
}): { definitions: FilterDefinition[]; values: FilterValues } {
    const { t } = useTranslation();
    const users = new Map(assignees.map((user) => [user.id, user.name]));

    for (const assignee of rowAssignees) {
        if (assignee !== null && !users.has(assignee.id)) {
            users.set(assignee.id, assignee.name);
        }
    }

    const definitions: FilterDefinition[] = [
        {
            key: 'status',
            label: t('exceptions.statusLabel'),
            type: 'select',
            defaultValue: 'open',
            options: STATUSES.map((status) => ({
                value: status,
                label: t(`exceptions.status.${status}`),
            })),
        },
        {
            key: 'assignee',
            label: t('assignee.column'),
            type: 'user',
            options: [
                { value: 'none', label: t('assignee.none'), icon: UserX },
                ...[...users].map(([id, name]) => ({
                    value: String(id),
                    label: name,
                })),
            ],
        },
        {
            key: 'environment',
            label: t('exceptions.environment'),
            type: 'multiSelect',
            options: environments.map((environment) => ({
                value: environment,
                label: environment,
            })),
        },
        {
            key: 'where',
            label: t('exceptions.context'),
            type: 'multiSelect',
            options: CONTEXT_KINDS.map((kind) => ({
                value: kind,
                label: t(`exceptions.kind.${kind}`),
            })),
        },
        {
            key: 'mine',
            param: 'assigned',
            label: t('assignee.mine'),
            type: 'boolean',
            queryValue: 'me',
        },
        {
            key: 'new',
            label: t('exceptions.views.new'),
            type: 'boolean',
            queryValue: '24h',
        },
    ];

    return {
        definitions,
        values: {
            status: filters.status,
            assignee: filters.assignees,
            environment: filters.environments,
            where: filters.where,
            mine: filters.isMine,
            new: filters.isNewOnly,
        },
    };
}
