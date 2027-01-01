import { router } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { CopySnippet } from '@/components/projects/copy-snippet';
import {
    AssigneeSelect,
    type AssigneeOption,
} from '@/components/reports/assignee-select';
import { Button } from '@/components/ui/button';
import { patchLocationQuery } from '@/lib/admin-query-params';
import { Badge } from '@/components/ui/badge';
import { FindingDismissalDialog } from '@/components/reports/finding-dismissal-dialog';
import { useClipboard } from '@/hooks/use-clipboard';
import projectsRoutes from '@/routes/projects';
import type { FindingLifecycle, IssueRow } from '@/types';
import { useDateFormat } from '@/lib/date-format';

/**
 * The status badges of a finding across reports (#18): dismissed, how often it came back.
 * Open and resolved are already told apart by the Findings tab filter.
 */
export function LifecycleBadges({
    lifecycle,
}: {
    lifecycle: FindingLifecycle;
}) {
    const { t } = useTranslation();

    return (
        <>
            {lifecycle.dismissal !== null ? (
                <Badge variant="muted">{t('findings.status.dismissed')}</Badge>
            ) : null}
            {lifecycle.reopenedCount > 0 ? (
                <Badge variant="warning">
                    {t('findings.reopened', { count: lifecycle.reopenedCount })}
                </Badge>
            ) : null}
        </>
    );
}

/**
 * The lifecycle part of the finding drawer (#18): who is on it (#254), first and last seen, when a report fixed it,
 * the active dismissal with its excubia.json ignore rule, the history, and (with
 * `can-dismiss-findings`) controls to dismiss or restore it.
 */
export function FindingLifecycleSection({
    finding,
    lifecycle,
    projectId,
    canDismiss,
    assignees = [],
}: {
    finding: IssueRow;
    lifecycle: FindingLifecycle;
    projectId: string;
    canDismiss: boolean;
    /** Who the finding may be assigned to (#254). */
    assignees?: AssigneeOption[];
}) {
    const { t } = useTranslation();
    const dates = useDateFormat();
    const [copiedText, copy] = useClipboard();
    const url = projectsRoutes.findings.update.url({
        project: projectId,
        finding: lifecycle.id,
    });
    const dismissal = lifecycle.dismissal;

    // Same fields as an `ignore` rule of excubia.json in qiick/excubia-core.
    const ignoreRule =
        dismissal === null
            ? null
            : JSON.stringify(
                  {
                      checkId: finding.checkId,
                      subject: finding.subject,
                      advisoryId: finding.advisoryId ?? null,
                      reason: dismissal.reason ?? '',
                      until: dismissal.until,
                  },
                  null,
                  4,
              );

    const visitHistory = (cursor: string | null): void => {
        patchLocationQuery({
            finding: finding.fingerprint ?? lifecycle.id,
            finding_history: cursor,
        });
        router.reload({ only: ['linkedFinding'] });
    };

    return (
        <>
            <AssigneeSelect
                id={`finding-assignee-${lifecycle.id}`}
                url={projectsRoutes.findings.assignee.url({
                    project: projectId,
                    finding: lifecycle.id,
                })}
                assignee={lifecycle.assignee}
                options={assignees}
                canAssign={canDismiss}
            />
            <section className="flex flex-col gap-2">
                <h3 className="text-sm font-medium">
                    {t('findings.lifecycle')}
                </h3>
                <dl className="grid grid-cols-[minmax(8rem,auto)_1fr] gap-x-4 gap-y-1.5 text-sm">
                    <dt className="text-muted-foreground">
                        {t('findings.firstSeen')}
                    </dt>
                    <dd>{dates.dateTime(lifecycle.firstSeenAt)}</dd>
                    <dt className="text-muted-foreground">
                        {t('findings.lastSeen')}
                    </dt>
                    <dd>{dates.dateTime(lifecycle.lastSeenAt)}</dd>
                </dl>
                <div className="flex flex-wrap items-center gap-1.5">
                    {lifecycle.resolvedAt !== null ? (
                        <Badge variant="success">
                            {t('findings.fixedOn', {
                                date: dates.dateTime(lifecycle.resolvedAt),
                            })}
                        </Badge>
                    ) : null}
                    <LifecycleBadges lifecycle={lifecycle} />
                </div>
                {dismissal !== null ? (
                    <p className="text-sm">
                        <span className="text-muted-foreground">
                            {dismissal.until !== null
                                ? t('findings.dismissedUntil', {
                                      date: dates.day(dismissal.until),
                                  })
                                : t('findings.dismissedForGood')}
                            {dismissal.by !== null
                                ? ` · ${t('findings.byUser', { name: dismissal.by })}`
                                : ''}
                            :
                        </span>{' '}
                        {dismissal.kind !== null
                            ? `${t(`findings.dismissalKinds.${dismissal.kind}`)} · `
                            : ''}
                        {dismissal.reason}
                    </p>
                ) : null}
                {canDismiss ? (
                    <div className="flex flex-wrap gap-2">
                        <FindingDismissalDialog
                            findingId={lifecycle.id}
                            isDismissed={dismissal !== null}
                            url={url}
                        />
                    </div>
                ) : null}
                {ignoreRule !== null ? (
                    <div className="flex flex-col gap-1">
                        <CopySnippet
                            label={t('findings.ignoreRule')}
                            text={ignoreRule}
                            copiedText={copiedText}
                            copy={copy}
                        />
                        <p className="text-xs text-muted-foreground">
                            {t('findings.ignoreRuleHint')}
                        </p>
                    </div>
                ) : null}
            </section>
            <section className="flex flex-col gap-2">
                <h3 className="text-sm font-medium">{t('findings.history')}</h3>
                {lifecycle.isOlderHistory ? (
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => visitHistory(null)}
                    >
                        {t('findings.latestHistory')}
                    </Button>
                ) : null}
                <ol className="divide-y rounded-md border">
                    {[...lifecycle.history].reverse().map((event, index) => (
                        <li
                            key={`${event.event}-${event.occurredAt}-${index}`}
                            className="flex flex-col gap-0.5 px-3 py-1.5 text-sm"
                        >
                            <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                                <span className="font-medium">
                                    {t(`findings.event.${event.event}`)}
                                </span>
                                <time
                                    dateTime={event.occurredAt}
                                    className="text-xs text-muted-foreground"
                                >
                                    {dates.dateTime(event.occurredAt)}
                                </time>
                            </div>
                            {event.release !== null ||
                            event.assignee !== null ||
                            event.by !== null ||
                            event.until !== null ||
                            event.dismissalKind !== null ||
                            event.reason !== null ? (
                                <span className="text-xs break-words text-muted-foreground">
                                    {[
                                        event.release !== null
                                            ? t('findings.inRelease', {
                                                  release: event.release,
                                              })
                                            : null,
                                        event.assignee !== null
                                            ? t('findings.toUser', {
                                                  name: event.assignee,
                                              })
                                            : null,
                                        event.by !== null
                                            ? t('findings.byUser', {
                                                  name: event.by,
                                              })
                                            : null,
                                        event.until !== null
                                            ? t('findings.untilDate', {
                                                  date: dates.day(event.until),
                                              })
                                            : null,
                                        event.dismissalKind !== null
                                            ? t(
                                                  `findings.dismissalKinds.${event.dismissalKind}`,
                                              )
                                            : null,
                                        event.reason,
                                    ]
                                        .filter((part) => part !== null)
                                        .join(' · ')}
                                </span>
                            ) : null}
                        </li>
                    ))}
                </ol>
                {lifecycle.olderHistoryCursor ? (
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() =>
                            visitHistory(lifecycle.olderHistoryCursor ?? null)
                        }
                    >
                        {t('findings.olderHistory')}
                    </Button>
                ) : null}
            </section>
        </>
    );
}
