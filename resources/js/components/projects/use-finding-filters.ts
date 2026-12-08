import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { FilterBarView } from '@/components/admin/filter-bar';
import {
    assigneeFilterDefinition,
    isAssignedToMeLinked,
    matchesAssigneeFilter,
    sortByAssignee,
    useAssigneeFilter,
    useAssigneeSort,
    useCurrentUserId,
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
import {
    getQueryParam,
    locationPageUrl,
    patchLocationQuery,
} from '@/lib/admin-query-params';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { isFirstSeenWithinLastDay, savedViewHref } from '@/lib/inbox-views';
import type { CheckCategory, LifecycleRow, Severity } from '@/types';

type FindingStatusFilter = LifecycleRow['lifecycle']['status'] | 'all';

const FINDING_STATUS_FILTERS: readonly FindingStatusFilter[] = [
    'open',
    'dismissed',
    'resolved',
    'all',
];

function readDismissalKind(value: unknown): FindingDismissalKind | undefined {
    return FINDING_DISMISSAL_KINDS.find((kind) => kind === value);
}

/** The Findings tab's status filter from `?status=` (#276), open by default. */
function findingStatusFromUrl(): FindingStatusFilter {
    const url = locationPageUrl();
    const value = getQueryParam(url, 'status');

    if (FINDING_STATUS_FILTERS.includes(value as FindingStatusFilter)) {
        return value as FindingStatusFilter;
    }

    return readDismissalKind(getQueryParam(url, 'dismissal_kind')) === undefined
        ? 'open'
        : 'dismissed';
}

/** Owns the findings filter bar and the subset of rows it shows. */
export function useFindingFilters(
    rows: LifecycleRow[],
    assignees: AssigneeOption[],
) {
    const { t } = useTranslation();
    const [status, setStatusFilter] =
        useState<FindingStatusFilter>(findingStatusFromUrl);
    const currentUserId = useCurrentUserId();
    const [isMine, setIsMineFilter] = useState(isAssignedToMeLinked);
    const [assigneeFilter, setAssigneeFilter] = useAssigneeFilter();
    const [sort, setSort] = useAssigneeSort();
    const [isNewOnly, setIsNewOnly] = useState(
        () => getQueryParam(locationPageUrl(), 'new') === '24h',
    );
    // The filters live in the URL (#276), so a saved view is a link and a view can be shared.
    const setStatus = (value: FindingStatusFilter): void => {
        setStatusFilter(value);
        patchLocationQuery({ status: value === 'open' ? null : value });
    };
    const setIsMine = (value: boolean): void => {
        setIsMineFilter(value);
        patchLocationQuery({ assigned: value ? 'me' : null });
    };
    const [dismissalKind, setDismissalKind] = useState(() =>
        readDismissalKind(getQueryParam(locationPageUrl(), 'dismissal_kind')),
    );
    const [search, setSearch] = useState('');
    const [severity, setSeverity] = useState<Severity | 'all'>('all');
    const [category, setCategory] = useState<CheckCategory | 'all'>('all');
    const [checkId, setCheckId] = useState('all');

    const checks = useMemo(
        () =>
            [
                ...new Map(
                    rows.map((row) => [
                        row.checkId,
                        checkLabel(t, row.checkId, row.checkName),
                    ]),
                ),
            ].map(([id, name]) => ({ id, name })),
        [rows, t],
    );
    const categories = CHECK_CATEGORIES.filter((item) =>
        rows.some((row) => row.category === item),
    );

    const needle = search.trim().toLowerCase();
    const matching = rows.filter(
        (row) =>
            (status === 'all' || row.lifecycle.status === status) &&
            (dismissalKind === undefined ||
                row.lifecycle.dismissal?.kind === dismissalKind) &&
            (!isMine || row.lifecycle.assignee?.id === currentUserId) &&
            matchesAssigneeFilter(row.lifecycle.assignee, assigneeFilter) &&
            (!isNewOnly ||
                isFirstSeenWithinLastDay(row.lifecycle.firstSeenAt)) &&
            (severity === 'all' || row.severity === severity) &&
            (category === 'all' || row.category === category) &&
            (checkId === 'all' || row.checkId === checkId) &&
            (needle === '' ||
                `${row.subject} ${row.message} ${row.advisoryId ?? ''}`
                    .toLowerCase()
                    .includes(needle)),
    );
    const filtered = sortByAssignee(
        matching,
        sort,
        (row) => row.lifecycle.assignee,
    );
    const hasActiveFilters =
        needle !== '' ||
        (status !== 'open' && status !== 'resolved') ||
        isMine ||
        assigneeFilter.length > 0 ||
        isNewOnly ||
        severity !== 'all' ||
        category !== 'all' ||
        checkId !== 'all' ||
        dismissalKind !== undefined;

    const openRows = rows.filter((row) => row.lifecycle.status === 'open');
    const savedViews: FilterBarView[] = [
        {
            id: 'open',
            label: t('findings.views.open'),
            href: savedViewHref({}),
            count: openRows.length,
        },
        {
            id: 'mine',
            label: t('findings.views.mine'),
            href: savedViewHref({ assigned: 'me' }),
            count: openRows.filter(
                (row) => row.lifecycle.assignee?.id === currentUserId,
            ).length,
        },
        {
            id: 'new',
            label: t('findings.views.new'),
            href: savedViewHref({ new: '24h' }),
            count: openRows.filter((row) =>
                isFirstSeenWithinLastDay(row.lifecycle.firstSeenAt),
            ).length,
        },
    ];
    const hasOtherFilters =
        status !== 'open' ||
        needle !== '' ||
        assigneeFilter.length > 0 ||
        severity !== 'all' ||
        category !== 'all' ||
        checkId !== 'all' ||
        dismissalKind !== undefined;
    const activeSavedViewId = hasOtherFilters
        ? undefined
        : isMine && !isNewOnly
          ? 'mine'
          : isNewOnly && !isMine
            ? 'new'
            : !isMine && !isNewOnly
              ? 'open'
              : undefined;
    // Every filter is a field of the filter bar (app-ui hard rule 9); the list filters in the
    // browser and shares the inbox filters through the URL.
    const findingFilters: FilterDefinition[] = [
        {
            key: 'status',
            label: t('findings.statusFilter'),
            type: 'select',
            defaultValue: 'open',
            options: FINDING_STATUS_FILTERS.map((item) => ({
                value: item,
                label: t(`findings.status.${item}`),
            })),
        },
        {
            key: 'dismissalKind',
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
            rows.map((row) => row.lifecycle.assignee),
        ),
        { key: 'mine', label: t('assignee.mine'), type: 'boolean' },
        { key: 'new', label: t('findings.views.new'), type: 'boolean' },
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
            options: categories.map((item) => ({
                value: item,
                label: t(`checks.category.${item}`),
            })),
        },
        {
            key: 'check',
            label: t('report.check'),
            type: 'select',
            options: checks.map((check) => ({
                value: check.id,
                label: check.name,
            })),
        },
    ];
    const findingFilterValues: FilterValues = {
        status,
        dismissalKind,
        assignee: assigneeFilter,
        mine: isMine,
        new: isNewOnly,
        severity: severity === 'all' ? undefined : severity,
        category: category === 'all' ? undefined : category,
        check: checkId === 'all' ? undefined : checkId,
    };
    const applyFindingFilters = (next: FilterValues): void => {
        const nextAssignees = Array.isArray(next.assignee) ? next.assignee : [];
        const isNextNewOnly = next.new === true;

        const nextKind = readDismissalKind(next.dismissalKind);
        const nextStatus =
            (next.status as FindingStatusFilter | undefined) ?? 'open';
        // Selecting a kind from the open view reveals the dismissed findings it applies to.
        const effectiveStatus =
            nextStatus === 'open' &&
            nextKind !== undefined &&
            nextKind !== dismissalKind
                ? 'dismissed'
                : nextStatus;
        const effectiveKind = effectiveStatus === 'open' ? undefined : nextKind;

        setStatus(effectiveStatus);
        setDismissalKind(effectiveKind);
        setIsMine(next.mine === true);
        setIsNewOnly(isNextNewOnly);
        patchLocationQuery({
            new: isNextNewOnly ? '24h' : null,
            dismissal_kind: effectiveKind ?? null,
        });
        setSeverity((next.severity as Severity | undefined) ?? 'all');
        setCategory((next.category as CheckCategory | undefined) ?? 'all');
        setCheckId(typeof next.check === 'string' ? next.check : 'all');

        if (nextAssignees.join(',') !== assigneeFilter.join(',')) {
            setAssigneeFilter(nextAssignees);
        }
    };

    // The empty state's Clear all filters: every finding filter and the search back to the defaults.
    const clearAllFilters = (): void => {
        setSearch('');
        setIsMine(false);
        setAssigneeFilter([]);
        setIsNewOnly(false);
        setDismissalKind(undefined);
        patchLocationQuery({ new: null, dismissal_kind: null });
        setStatus('open');
        setSeverity('all');
        setCategory('all');
        setCheckId('all');
    };

    return {
        status,
        currentUserId,
        sort,
        setSort,
        search,
        setSearch,
        savedViews,
        activeSavedViewId,
        findingFilters,
        findingFilterValues,
        applyFindingFilters,
        clearAllFilters,
        filtered,
        hasActiveFilters,
    };
}
