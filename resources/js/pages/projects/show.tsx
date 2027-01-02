import { Head, router } from '@inertiajs/react';
import { Activity, RefreshCw } from 'lucide-react';
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { PageLayout } from '@/components/layout/page-layout';
import { AiUsageView } from '@/components/reports/ai-usage-view';
import { ProgressiveLoadButton } from '@/components/admin/progressive-load-button';
import { AlertsView } from '@/components/reports/alerts-view';
import { useAlertLists } from '@/components/reports/use-alert-lists';
import type { AssigneeOption } from '@/components/reports/assignee-select';
import {
    ExceptionsView,
    type ExceptionInbox,
} from '@/components/reports/exceptions-view';
import type { FindingFix } from '@/components/reports/fix-actions';
import { LicensesView } from '@/components/reports/licenses-view';
import { RuntimeView } from '@/components/reports/runtime-view';
import { ScheduleView } from '@/components/reports/schedule-view';
import {
    DEFAULT_TIME_RANGE,
    TimeRangePicker,
} from '@/components/reports/time-range-picker';
import { Button } from '@/components/ui/button';
import { ProjectPinButton } from '@/components/project-pin-button';
import {
    IngestRejectionsAlert,
    type IngestRejectionRow,
} from '@/components/projects/ingest-rejections-alert';
import { ProjectAvatar } from '@/components/projects/project-avatar';
import AppLayout from '@/layouts/app-layout';
import projectsRoutes from '@/routes/projects';
import type {
    AiUsageSummary,
    BreadcrumbItem,
    ExceptionGroupRow,
    ExceptionsOverview,
    AttentionGroups,
    LifecycleRow,
    LiveHealthCheck,
    ProjectAlerts,
    ProjectRow,
    ReportHealth,
    RuntimeDeploy,
    RuntimeSummary,
    ScheduledTaskRow,
    ScheduleTimelinePoint,
    TimeRange,
    UpgradePlanStep,
} from '@/types';
import type {
    ProjectView,
    ProjectViewCounts,
} from '@/components/projects/project-tabs';
import { ProjectTabs } from '@/components/projects/project-tabs';
import { SystemProjectBadge } from '@/components/projects/system-project-badge';
import type { DashboardHistory, RuntimeOverview } from '@/types/dashboard';
import { OverviewView } from '@/components/projects/overview/overview-view';
import type { OverviewDeploys } from '@/components/projects/overview/overview-view';
import { FindingsView } from '@/components/projects/findings-view';
import type { FindingInbox } from '@/components/projects/use-finding-filters';
import { PlanView } from '@/components/projects/plan-view';
import { HistoryView } from '@/components/projects/history-view';
import type {
    HistoryChartPoint,
    HistoryReport,
} from '@/components/projects/history-view';
import type { Paginated } from '@/types/admin';

/**
 * Project page: an overview of the latest report (runtimes and their support, findings per
 * severity, the report itself), the findings table with filters, the upgrade plan and the
 * report history. The views are shadcn line tabs under the header, each its own URL
 * (`/projects/{slug}/{view}`), so links, back and bookmarks work; the header keeps the actions.
 */
export default function ProjectShow({
    project,
    view,
    upgradePlan = [],
    reports,
    historyChart = [],
    overviewDeploys = { count: 0, latest: null },
    findingFixes = {},
    issues = null,
    findingInbox = null,
    linkedFinding = null,
    canDismissFindings = false,
    health = null,
    liveHealth = [],
    kpiHistory = {},
    range = DEFAULT_TIME_RANGE,
    runtime = null,
    overviewRuntime = null,
    ai = null,
    exceptions = [],
    exceptionInbox,
    linkedException = null,
    exceptionsOverview = null,
    hasExceptions = false,
    schedule = [],
    scheduleTimeline = [],
    deploys = [],
    alerts = null,
    canManageAlerts = false,
    canManageExceptions = false,
    assignees = [],
    canRefreshReport = false,
    ingestRejections = [],
    ambiguousScheduleTaskIds = 0,
    isUpgradePlanMcpToolAvailable = false,
    viewCounts,
}: {
    /** Open items behind the Exceptions and Findings tabs (#275), for the tab markers. */
    viewCounts?: ProjectViewCounts;
    /** Who an exception group or a finding may be assigned to (#254). */
    assignees?: AssigneeOption[];
    /** The time range of the runtime, exceptions and schedule tabs (#113). */
    range?: TimeRange;
    /** Alert history, mutes and maintenance windows (#114), on the Alerts tab only. */
    alerts?: ProjectAlerts | null;
    canManageAlerts?: boolean;
    runtime?: RuntimeSummary | null;
    overviewRuntime?: RuntimeOverview | null;
    /** AI usage and estimated cost (#129), on the AI tab only. */
    ai?: AiUsageSummary | null;
    exceptions?: ExceptionGroupRow[];
    exceptionInbox?: ExceptionInbox;
    linkedException?: ExceptionGroupRow | null;
    /** Exceptions of the overview's Application section (#250). */
    exceptionsOverview?: ExceptionsOverview | null;
    hasExceptions?: boolean;
    /** Scheduled tasks and their status (#110), on the Schedule tab only. */
    schedule?: ScheduledTaskRow[];
    scheduleTimeline?: ScheduleTimelinePoint[];
    /** Deploys of the range, for the Exceptions and Schedule charts (#106). */
    deploys?: RuntimeDeploy[];
    canManageExceptions?: boolean;
    canRefreshReport?: boolean;
    /** Pushes of the project rejected in the last 24 hours, on the overview only. */
    ingestRejections?: IngestRejectionRow[];
    /** Task ids of the applied schedule left out as ambiguous, on the overview only. */
    ambiguousScheduleTaskIds?: number;
    /** MCP serves `get-upgrade-plan` (#469), on the Plan tab only. */
    isUpgradePlanMcpToolAvailable?: boolean;
    /** The upgrade plan of the latest report, on the Plan tab only. */
    upgradePlan?: UpgradePlanStep[];
    /** Ready command and prompt per finding the tab shows, keyed by `checkId|subject|advisoryId` (#78). */
    findingFixes?: Record<string, FindingFix>;
    /** The findings that warn or fail, problems first (#109), on the overview only. */
    issues?: AttentionGroups | null;
    /** One page of the finding lifecycle (#18), on the Findings tab only. */
    findingInbox?: FindingInbox | null;
    linkedFinding?: LifecycleRow | null;
    canDismissFindings?: boolean;
    /** Health summary of the latest report (#108, #109), on the overview and Licenses tabs. */
    health?: ReportHealth | null;
    /** Minute-level health per check and server (#115), on the overview only. */
    liveHealth?: LiveHealthCheck[];
    kpiHistory?: DashboardHistory;
    project: ProjectRow;
    /** The tab, from the URL (`/projects/{slug}` or `/projects/{slug}/{view}`). */
    view: ProjectView;
    reports?: Paginated<HistoryReport>;
    historyChart?: HistoryChartPoint[];
    overviewDeploys?: OverviewDeploys;
}) {
    const { t } = useTranslation();
    const alertLists = useAlertLists(
        project.id,
        view === 'alerts' ? alerts : null,
    );

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            { title: t('projects.title'), href: projectsRoutes.index.url() },
            {
                title: project.name,
                href: projectsRoutes.show.url(project.slug),
                leading: (
                    <ProjectAvatar
                        slug={project.slug}
                        name={project.name}
                        logoUrl={project.logo_url}
                        size="xs"
                    />
                ),
            },
        ],
        [project.name, project.slug, project.logo_url, t],
    );

    const latest = project.latest_report ?? null;
    // The system project runs its checks on demand; other projects push their own reports.
    const refreshReport = canRefreshReport
        ? () =>
              router.post(
                  projectsRoutes.systemReport.url(project.id),
                  {},
                  { preserveScroll: true },
              )
        : null;

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                <>
                    <ProjectPinButton project={project} />
                    {project.is_system ? <SystemProjectBadge /> : null}
                    {alertLists.button !== null ? (
                        <ProgressiveLoadButton {...alertLists.button} />
                    ) : null}
                    {refreshReport !== null ? (
                        <Button type="button" onClick={refreshReport}>
                            <RefreshCw className="size-4" />
                            {t('report.refresh')}
                        </Button>
                    ) : null}
                </>
            }
        >
            <Head title={project.name} />
            <ProjectTabs slug={project.slug} view={view} counts={viewCounts} />
            {view === 'findings' && findingInbox !== null ? (
                // The filter bar never disappears: it shows even before the first report, with
                // the empty state in place of the table (#615).
                <FindingsView
                    inbox={findingInbox}
                    linkedFinding={linkedFinding}
                    fixes={findingFixes}
                    projectId={project.id}
                    latestReceivedAt={latest?.received_at ?? null}
                    canDismiss={canDismissFindings}
                    assignees={assignees}
                />
            ) : view === 'schedule' ? (
                <ScheduleView
                    slug={project.slug}
                    tasks={schedule}
                    timeline={scheduleTimeline}
                    range={range}
                    deploys={deploys}
                />
            ) : view === 'alerts' && alerts !== null ? (
                <AlertsView
                    projectId={project.id}
                    alerts={
                        alertLists.rows === null
                            ? alerts
                            : { ...alerts, ...alertLists.rows }
                    }
                    canManage={canManageAlerts}
                />
            ) : view === 'exceptions' && exceptionInbox !== undefined ? (
                <ExceptionsView
                    projectId={project.id}
                    slug={project.slug}
                    inbox={exceptionInbox}
                    linkedException={linkedException}
                    hasExceptions={hasExceptions}
                    range={range}
                    deploys={deploys}
                    canManage={canManageExceptions}
                    assignees={assignees}
                />
            ) : (
                <PageLayout
                    scrollContent
                    filtersRight={
                        (view === 'runtime' && runtime !== null) ||
                        (view === 'ai' && ai !== null) ? (
                            <TimeRangePicker
                                slug={project.slug}
                                view={view}
                                range={range}
                            />
                        ) : undefined
                    }
                >
                    {view === 'overview' ? (
                        <IngestRejectionsAlert
                            rows={ingestRejections}
                            ambiguousTaskIds={ambiguousScheduleTaskIds}
                        />
                    ) : null}
                    {view === 'history' ? (
                        reports && (
                            <HistoryView
                                reports={reports}
                                chart={historyChart}
                            />
                        )
                    ) : view === 'runtime' ? (
                        <RuntimeView
                            runtime={runtime}
                            slug={project.slug}
                            kpiHistory={kpiHistory}
                        />
                    ) : view === 'ai' ? (
                        <AiUsageView
                            projectId={project.id}
                            slug={project.slug}
                            ai={ai}
                            canManage={canManageAlerts}
                        />
                    ) : latest === null ? (
                        <PageEmptyState
                            icon={Activity}
                            title={t('dashboard.noReports')}
                            description={
                                project.is_system
                                    ? t('report.systemEmpty')
                                    : t('report.empty')
                            }
                        />
                    ) : view === 'plan' ? (
                        <PlanView
                            projectName={project.name}
                            latest={latest}
                            upgradePlan={upgradePlan}
                            isMcpToolAvailable={isUpgradePlanMcpToolAvailable}
                        />
                    ) : view === 'licenses' ? (
                        <LicensesView licenses={health?.licenses ?? null} />
                    ) : (
                        <OverviewView
                            project={project}
                            openFindings={viewCounts?.findings.count ?? 0}
                            latest={latest}
                            kpiHistory={kpiHistory}
                            deploys={overviewDeploys}
                            issues={issues}
                            health={health}
                            liveHealth={liveHealth}
                            fixes={findingFixes}
                            runtime={overviewRuntime}
                            exceptions={exceptions}
                            exceptionsOverview={exceptionsOverview}
                            onRefresh={refreshReport}
                        />
                    )}
                </PageLayout>
            )}
        </AppLayout>
    );
}
