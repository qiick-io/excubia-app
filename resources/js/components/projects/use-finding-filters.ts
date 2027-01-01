import { useTranslation } from 'react-i18next';
import type { DataTableSort } from '@/components/admin/data-table';
import type { FilterBarView } from '@/components/admin/filter-bar';
import {
    assigneeFilterDefinition,
    type AssigneeOption,
} from '@/components/reports/assignee-select';
import {
    CHECK_CATEGORIES,
    checkLabel,
} from '@/components/reports/check-details';
import { SEVERITIES } from '@/components/reports/severity-badge';
import {
    FINDING_DISMISSAL_KINDS,
    type FindingDismissalKind,
} from '@/enums/finding-dismissal-kind';
import { filterValuesToParams } from '@/lib/filter-bar';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { savedViewHref } from '@/lib/inbox-views';
import type { CheckCategory, LifecycleRow, Severity } from '@/types';
import type { Paginated } from '@/types/admin';

const STATUSES = ['open', 'dismissed', 'resolved', 'all'] as const;

/** One page of the Findings tab and what the server filtered it by (`FindingInboxService`). */
export type FindingInbox = {
    findings: Paginated<LifecycleRow>;
    /** The filters the server read from the query (`FindingInboxData::filters()`). */
    filters: {
        status: (typeof STATUSES)[number];
        dismissalKind: FindingDismissalKind | null;
        search: string;
        isMine: boolean;
        isNewOnly: boolean;
        assignees: string[];
        severity: Severity | null;
        category: CheckCategory | null;
        check: string | null;
        direction: DataTableSort['direction'] | null;
    };
    counts: { all: number; open: number; mine: number; new: number };
    /** The options of the filters, from every finding of the project. */
    checkOptionsTotal: number;
    assigneeOptionsTotal: number;
    checks: { id: string; name: string | null }[];
    categories: CheckCategory[];
    assignees: AssigneeOption[];
};

/**
 * The filter bar of the Findings tab (app-ui `docs/list-page.md`): definitions, values and saved
 * views. The values come from the server's normalized filters, never from the raw address.
 */
export function useFindingFilters(
    inbox: FindingInbox,
    assignees: AssigneeOption[],
) {
    const { t } = useTranslation();
    const { filters, counts } = inbox;
    const definitions: FilterDefinition[] = [
        {
            key: 'status',
            label: t('findings.statusFilter'),
            type: 'select',
            defaultValue: 'open',
            options: STATUSES.map((item) => ({
                value: item,
                label: t(`findings.status.${item}`),
            })),
        },
        {
            key: 'dismissalKind',
            param: 'dismissal_kind',
            label: t('findings.dismissalKind'),
            type: 'select',
            options: FINDING_DISMISSAL_KINDS.map((kind) => ({
                value: kind,
                label: t(`findings.dismissalKinds.${kind}`),
            })),
        },
        assigneeFilterDefinition(
            { column: t('assignee.column'), none: t('assignee.none') },
            assignees,
            inbox.assignees,
        ),
        {
            key: 'mine',
            param: 'assigned',
            label: t('assignee.mine'),
            type: 'boolean',
            queryValue: 'me',
        },
        {
            key: 'new',
            label: t('findings.views.new'),
            type: 'boolean',
            queryValue: '24h',
        },
        {
            key: 'severity',
            label: t('report.severityLabel'),
            type: 'select',
            options: SEVERITIES.map((item) => ({
                value: item,
                label: t(`report.severity.${item}`),
            })),
        },
        {
            key: 'category',
            label: t('checks.categoryLabel'),
            type: 'select',
            options: CHECK_CATEGORIES.filter((item) =>
                inbox.categories.includes(item),
            ).map((item) => ({
                value: item,
                label: t(`checks.category.${item}`),
            })),
        },
        {
            key: 'check',
            label: t('report.check'),
            type: 'select',
            options: inbox.checks.map((check) => ({
                value: check.id,
                label: checkLabel(t, check.id, check.name),
            })),
        },
    ];
    const values: FilterValues = {
        status: filters.status,
        dismissalKind: filters.dismissalKind ?? undefined,
        assignee: filters.assignees,
        mine: filters.isMine,
        new: filters.isNewOnly,
        severity: filters.severity ?? undefined,
        category: filters.category ?? undefined,
        check: filters.check ?? undefined,
    };

    /** The query of the next filters. A dismissal kind only applies to dismissed findings. */
    const toParams = (next: FilterValues): Record<string, string | null> => {
        const status = next.status ?? 'open';
        const isKindChosen =
            next.dismissalKind !== undefined &&
            next.dismissalKind !== values.dismissalKind;
        const nextStatus =
            status === 'open' && isKindChosen ? 'dismissed' : status;

        return filterValuesToParams(definitions, {
            ...next,
            status: nextStatus,
            dismissalKind:
                nextStatus === 'open' ? undefined : next.dismissalKind,
        });
    };

    const savedViews: FilterBarView[] = [
        {
            id: 'open',
            label: t('findings.views.open'),
            href: savedViewHref({}),
            count: counts.open,
        },
        {
            id: 'mine',
            label: t('findings.views.mine'),
            href: savedViewHref({ assigned: 'me' }),
            count: counts.mine,
        },
        {
            id: 'new',
            label: t('findings.views.new'),
            href: savedViewHref({ new: '24h' }),
            count: counts.new,
        },
    ];
    // Filters no saved view sets: while any is on, no view is the active one.
    const hasNarrowingFilters =
        filters.search !== '' ||
        filters.assignees.length > 0 ||
        filters.severity !== null ||
        filters.category !== null ||
        filters.check !== null ||
        filters.dismissalKind !== null;
    const activeSavedViewId =
        filters.status !== 'open' || hasNarrowingFilters
            ? undefined
            : filters.isMine && !filters.isNewOnly
              ? 'mine'
              : filters.isNewOnly && !filters.isMine
                ? 'new'
                : !filters.isMine && !filters.isNewOnly
                  ? 'open'
                  : undefined;

    return {
        definitions,
        values,
        toParams,
        savedViews,
        activeSavedViewId,
        hasActiveFilters:
            hasNarrowingFilters ||
            filters.isMine ||
            filters.isNewOnly ||
            (filters.status !== 'open' && filters.status !== 'resolved'),
    };
}
