import { Clock, RefreshCw } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { ApplicationSection } from '@/components/reports/application-section';
import type { FindingFix } from '@/components/reports/fix-actions';
import {
    DependenciesCard,
    InfrastructureCard,
} from '@/components/reports/health-cards';
import { ReleaseLabel } from '@/components/reports/release-label';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import type {
    ExceptionGroupRow,
    ExceptionsOverview,
    HealthReportSummary,
    AttentionGroups,
    LiveHealthCheck,
    ProjectRow,
    ReportHealth,
} from '@/types';
import type { AttentionItem } from '@/components/projects/overview/needs-attention-card';
import { NeedsAttentionCard } from '@/components/projects/overview/needs-attention-card';
import { OverviewBoard } from '@/components/projects/overview/overview-board';
import type { DashboardHistory, RuntimeOverview } from '@/types/dashboard';
import { RuntimesCard } from '@/components/projects/overview/runtimes-card';
import { ChecksCard } from '@/components/projects/overview/checks-card';
import { LiveHealthCard } from '@/components/projects/overview/live-health-card';
import { relativeTime, findingKey } from '@/lib/report-format';

const ATTENTION_EXCEPTIONS = 3;

export type OverviewDeploys = {
    count: number;
    latest: Pick<HealthReportSummary, 'release' | 'deployed_at'> | null;
};

/**
 * Problems first: a warning when the report is stale (#292), since every number below is as old
 * as the report; the Board KPIs for findings,
 * checks, runtimes and, when the project pushes them, exceptions and requests; then what needs
 * attention, worst first, with its fix; then the infrastructure, dependencies and runtimes
 * next to the checks that did not pass; then the application's routes, jobs and exceptions.
 */
export function OverviewView({
    project,
    openFindings,
    latest,
    kpiHistory,
    deploys,
    issues,
    health,
    liveHealth,
    fixes,
    runtime,
    exceptions,
    exceptionsOverview,
    onRefresh,
}: {
    project: ProjectRow;
    openFindings: number;
    latest: HealthReportSummary;
    kpiHistory: DashboardHistory;
    /** Reports sent with `excubia push --deploy`, newest first (#106). */
    deploys: OverviewDeploys;
    issues: AttentionGroups | null;
    health: ReportHealth | null;
    liveHealth: LiveHealthCheck[];
    fixes: Record<string, FindingFix>;
    runtime: RuntimeOverview | null;
    exceptions: ExceptionGroupRow[];
    exceptionsOverview: ExceptionsOverview | null;
    /** Runs the checks again; null when the user cannot (only the system project refreshes). */
    onRefresh: (() => void) | null;
}) {
    const { t, i18n } = useTranslation();

    const openExceptions = exceptions.filter(
        (group) => group.status === 'open',
    );
    const items: AttentionItem[] = [
        // Already problems-first: failing infrastructure, then by severity (#109).
        ...(issues?.groups ?? []).map(({ count, findings }): AttentionItem =>
            count === 1
                ? {
                      kind: 'finding',
                      key: findingKey(findings[0]),
                      finding: findings[0],
                      fix: fixes[findingKey(findings[0])] ?? null,
                  }
                : {
                      kind: 'group',
                      key: `group-${findingKey(findings[0])}`,
                      count,
                      findings,
                  },
        ),
        ...openExceptions
            .slice(0, ATTENTION_EXCEPTIONS)
            .map((group): AttentionItem => ({
                kind: 'exception',
                key: `exception-${group.id}`,
                group,
            })),
    ];

    const lastDeploy = deploys.latest;
    const currentRelease = latest.release ?? lastDeploy?.release ?? null;
    const reportAge = relativeTime(latest.received_at, i18n.language);

    return (
        <div className="flex flex-col gap-4">
            {project.is_stale ? (
                <Alert variant="warning">
                    <Clock />
                    <AlertTitle>{t('report.overview.stale.title')}</AlertTitle>
                    <AlertDescription>
                        <p>
                            {t(
                                onRefresh === null
                                    ? 'report.overview.stale.descriptionPush'
                                    : 'report.overview.stale.description',
                                { time: reportAge },
                            )}
                        </p>
                        {onRefresh !== null ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="mt-1"
                                onClick={onRefresh}
                            >
                                <RefreshCw className="size-3.5" />
                                {t('report.refresh')}
                            </Button>
                        ) : null}
                    </AlertDescription>
                </Alert>
            ) : null}
            <OverviewBoard
                slug={project.slug}
                openFindings={openFindings}
                latest={latest}
                history={kpiHistory}
                hasExceptions={exceptions.length > 0}
                runtime={runtime}
            />

            {(project.environment || latest.excubia_version) && (
                <p className="text-sm text-muted-foreground">
                    {[
                        project.environment &&
                            t('report.overview.environment', {
                                environment: project.environment,
                            }),
                        latest.excubia_version &&
                            t('report.coreVersion', {
                                version: latest.excubia_version,
                            }),
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </p>
            )}

            {currentRelease !== null || lastDeploy !== null ? (
                <p className="flex flex-wrap items-baseline gap-x-2 text-sm text-muted-foreground">
                    <span>{t('report.overview.release')}</span>
                    {currentRelease !== null ? (
                        <ReleaseLabel release={currentRelease} />
                    ) : null}
                    {lastDeploy?.deployed_at
                        ? t('report.overview.lastDeploy', {
                              time: relativeTime(
                                  lastDeploy.deployed_at,
                                  i18n.language,
                              ),
                          })
                        : t('report.overview.noDeploy')}
                    {deploys.count > 0 &&
                        t('report.overview.deployCount', {
                            count: deploys.count,
                        })}
                </p>
            ) : null}

            {liveHealth.length > 0 ? (
                <LiveHealthCard checks={liveHealth} />
            ) : null}

            <NeedsAttentionCard
                slug={project.slug}
                items={items}
                total={(issues?.total ?? 0) + openExceptions.length}
            />

            {/*
             * The short cards stack in one column next to the checks (#329). The stack sets the
             * row height; the checks card fills it and scrolls its table inside, so neither
             * column leaves a hole (app-ui docs/dashboard.md, "Card grids"). Without a report's
             * health data there are no checks, and the runtimes card takes the whole row.
             */}
            {health !== null ? (
                <section className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                    <div className="flex flex-col gap-4 xl:col-span-5">
                        <InfrastructureCard health={health} />
                        <DependenciesCard slug={project.slug} health={health} />
                        <RuntimesCard latest={latest} />
                    </div>
                    <ChecksCard
                        health={health}
                        // h-0 + min-h-full: the card takes the row height without adding to it.
                        className="xl:col-span-7 xl:h-0 xl:min-h-full"
                    />
                </section>
            ) : (
                <RuntimesCard latest={latest} />
            )}

            <ApplicationSection
                slug={project.slug}
                runtime={runtime}
                exceptions={exceptionsOverview}
            />
        </div>
    );
}
