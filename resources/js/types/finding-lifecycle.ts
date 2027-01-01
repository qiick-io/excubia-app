import type { FindingDismissalKind } from '@/enums/finding-dismissal-kind';
import type { IssueRow } from './projects';

/** One step of a finding's history (#18). */
type FindingHistoryEvent = {
    event:
        | 'opened'
        | 'resolved'
        | 'reopened'
        | 'dismissed'
        | 'undismissed'
        | 'resurfaced'
        | 'assigned'
        | 'unassigned';
    occurredAt: string;
    release: string | null;
    by: string | null;
    dismissalKind: FindingDismissalKind | null;
    reason: string | null;
    until: string | null;
    /** Who the finding was assigned to by this event (#254). */
    assignee: string | null;
};

/** A finding across reports (`FindingLifecycleService::forPage`, #18). */
export type FindingLifecycle = {
    id: string;
    status: 'open' | 'dismissed' | 'resolved';
    firstSeenAt: string;
    lastSeenAt: string;
    resolvedAt: string | null;
    reopenedCount: number;
    /** The active dismissal; `until` is the last day (`YYYY-MM-DD`), null for good. */
    dismissal: {
        kind: FindingDismissalKind | null;
        reason: string | null;
        until: string | null;
        by: string | null;
        at: string | null;
    } | null;
    /** Who is on it (#254). */
    assignee: { id: string; name: string } | null;
    history: FindingHistoryEvent[];
    olderHistoryCursor?: string | null;
    isOlderHistory?: boolean;
};

/** A row of the Findings tab: the last report row of the finding and its lifecycle. */
export type LifecycleRow = IssueRow & { lifecycle: FindingLifecycle };
