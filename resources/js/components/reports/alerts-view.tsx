import { FormValidationFocus } from '@/hooks/use-focus-first-invalid';
import { router, useForm } from '@inertiajs/react';
import { BellOff, MoreHorizontal, Plus, Trash2, Wrench } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { CollectionCoverage } from '@/components/admin/collection-coverage';
import { Combobox } from '@/components/admin/combobox';
import { TimePicker } from '@/components/admin/time-picker';
import { InfoHint } from '@/components/info-hint';
import { EmptyStatus } from '@/components/empty-status';
import { PageLayout, TablePanel } from '@/components/layout/page-layout';
import { SeverityBadge } from '@/components/reports/severity-badge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardAction,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { timezoneComboboxOptions } from '@/lib/timezone-combobox-options';
import projectsRoutes from '@/routes/projects';
import type {
    AlertHistoryRow,
    AlertStatus,
    MaintenanceWindowRow,
    ProjectAlerts,
} from '@/types';
import { useDateFormat } from '@/lib/date-format';
import { DatePicker } from '@/components/admin/date-picker';
import { hasInvalidDateDraft } from '@/lib/date-format';

const DURATIONS = ['1h', '24h', '7d', 'forever'] as const;

const WEEKDAYS = [1, 2, 3, 4, 5, 6, 7] as const;

const STATUS_VARIANTS: Record<
    AlertStatus,
    'success' | 'destructive' | 'info' | 'muted' | 'warning'
> = {
    sent: 'success',
    failed: 'destructive',
    queued: 'info',
    suppressed: 'warning',
    skipped: 'muted',
};

/** The browser's timezone, the default of a new window. */
function browserTimezone(): string {
    return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
}

/**
 * The project's Alerts tab (#114): a notice while maintenance mode pauses alerts, the
 * maintenance windows and the mutes in force side by side, then the alert history (sent,
 * failed, suppressed with its reason, skipped). Each history row can mute its rule or its issue
 * for 1 h, 24 h, 7 d or forever; editors add windows in a drawer.
 */
export function AlertsView({
    projectId,
    alerts,
    canManage,
}: {
    projectId: string;
    alerts: ProjectAlerts;
    canManage: boolean;
}) {
    const { t } = useTranslation();
    const dates = useDateFormat();
    const [isAddingWindow, setIsAddingWindow] = useState(false);

    const remove = (url: string): void =>
        router.delete(url, { preserveScroll: true });

    return (
        <Drawer
            direction="right"
            open={isAddingWindow}
            onOpenChange={setIsAddingWindow}
        >
            <PageLayout scrollContent>
                <div className="flex flex-col gap-4">
                    {alerts.isInMaintenanceMode ? (
                        <Alert variant="warning">
                            <Wrench />
                            <AlertTitle>
                                {t('alerts.maintenanceModeTitle')}
                            </AlertTitle>
                            <AlertDescription>
                                {t('alerts.maintenanceModeDescription')}
                            </AlertDescription>
                        </Alert>
                    ) : null}

                    <div className="grid gap-4 lg:grid-cols-2">
                        <Card>
                            <CardHeader>
                                <CardTitle className="flex items-center gap-1">
                                    {t('alerts.windowsTitle')}
                                    <InfoHint
                                        label={t('common.aboutTopic', {
                                            topic: t('alerts.windowsTitle'),
                                        })}
                                    >
                                        {t('alerts.windowsDescription')}
                                    </InfoHint>
                                </CardTitle>
                                {canManage ? (
                                    <CardAction>
                                        <Button
                                            variant="outline"
                                            onClick={() =>
                                                setIsAddingWindow(true)
                                            }
                                        >
                                            <Plus />
                                            {t('alerts.addWindow')}
                                        </Button>
                                    </CardAction>
                                ) : null}
                            </CardHeader>
                            <CardContent>
                                {alerts.windows.length === 0 ? (
                                    <EmptyStatus>
                                        {t('alerts.noWindows')}
                                    </EmptyStatus>
                                ) : (
                                    <ul className="divide-y">
                                        {alerts.windows.map((window) => (
                                            <li
                                                key={window.id}
                                                className="flex items-center gap-3 py-2"
                                            >
                                                <div className="min-w-0 flex-1">
                                                    <div className="flex items-center gap-2 font-medium">
                                                        <span className="truncate">
                                                            {window.name}
                                                        </span>
                                                        {window.is_active ? (
                                                            <Badge variant="warning">
                                                                {t(
                                                                    'alerts.windowActive',
                                                                )}
                                                            </Badge>
                                                        ) : null}
                                                    </div>
                                                    <div className="text-xs text-muted-foreground">
                                                        <WindowSchedule
                                                            window={window}
                                                        />
                                                    </div>
                                                </div>
                                                {canManage ? (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        aria-label={t(
                                                            'alerts.removeWindow',
                                                            {
                                                                name: window.name,
                                                            },
                                                        )}
                                                        onClick={() =>
                                                            remove(
                                                                projectsRoutes.maintenanceWindows.destroy.url(
                                                                    {
                                                                        project:
                                                                            projectId,
                                                                        maintenanceWindow:
                                                                            window.id,
                                                                    },
                                                                ),
                                                            )
                                                        }
                                                    >
                                                        <Trash2 />
                                                    </Button>
                                                ) : null}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                <CollectionCoverage
                                    shown={alerts.windows.length}
                                    total={alerts.windowsTotal}
                                />
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>{t('alerts.mutesTitle')}</CardTitle>
                            </CardHeader>
                            <CardContent>
                                {alerts.mutes.length === 0 ? (
                                    <EmptyStatus>
                                        {t('alerts.noMutes')}
                                    </EmptyStatus>
                                ) : (
                                    <ul className="divide-y">
                                        {alerts.mutes.map((mute) => (
                                            <li
                                                key={mute.id}
                                                className="flex items-center gap-3 py-2"
                                            >
                                                <div className="min-w-0 flex-1">
                                                    <div className="truncate text-sm">
                                                        {t(
                                                            `alerts.eventLabels.${mute.event}`,
                                                            {
                                                                defaultValue:
                                                                    mute.event,
                                                            },
                                                        )}{' '}
                                                        <span className="font-mono text-xs text-muted-foreground">
                                                            {mute.event}
                                                        </span>
                                                    </div>
                                                    <div className="truncate text-xs text-muted-foreground">
                                                        {mute.is_issue
                                                            ? mute.label
                                                            : t(
                                                                  'alerts.wholeRule',
                                                              )}
                                                        {' · '}
                                                        {mute.until === null
                                                            ? t(
                                                                  'alerts.forever',
                                                              )
                                                            : t(
                                                                  'alerts.until',
                                                                  {
                                                                      time: dates.dateTime(
                                                                          mute.until,
                                                                      ),
                                                                  },
                                                              )}
                                                    </div>
                                                </div>
                                                {canManage ? (
                                                    <Button
                                                        variant="outline"
                                                        onClick={() =>
                                                            remove(
                                                                projectsRoutes.alertMutes.destroy.url(
                                                                    {
                                                                        project:
                                                                            projectId,
                                                                        alertMute:
                                                                            mute.id,
                                                                    },
                                                                ),
                                                            )
                                                        }
                                                    >
                                                        {t('alerts.unmute')}
                                                    </Button>
                                                ) : null}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                <CollectionCoverage
                                    shown={alerts.mutes.length}
                                    total={alerts.mutesTotal}
                                />
                            </CardContent>
                        </Card>
                    </div>

                    <Card className="gap-0 py-0">
                        <CardHeader className="py-4">
                            <CardTitle>{t('alerts.historyTitle')}</CardTitle>
                            <CardDescription>
                                {t('alerts.historyDescription')}
                            </CardDescription>
                        </CardHeader>
                        {alerts.history.length === 0 ? (
                            <CardContent className="pb-4">
                                <EmptyStatus>
                                    {t('alerts.noHistory')}
                                </EmptyStatus>
                            </CardContent>
                        ) : (
                            <TablePanel>
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {t('alerts.time')}
                                            </TableHead>
                                            <TableHead>
                                                {t('alerts.alert')}
                                            </TableHead>
                                            <TableHead>
                                                {t('alerts.statusLabel')}
                                            </TableHead>
                                            {canManage ? (
                                                <TableHead>
                                                    <span className="sr-only">
                                                        {t('alerts.actions')}
                                                    </span>
                                                </TableHead>
                                            ) : null}
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {alerts.history.map((alert) => (
                                            <HistoryRow
                                                key={alert.id}
                                                projectId={projectId}
                                                alert={alert}
                                                canManage={canManage}
                                            />
                                        ))}
                                    </TableBody>
                                </Table>
                            </TablePanel>
                        )}
                    </Card>
                </div>
            </PageLayout>
            {canManage ? (
                <MaintenanceWindowDrawer
                    projectId={projectId}
                    onDone={() => setIsAddingWindow(false)}
                />
            ) : null}
        </Drawer>
    );
}

/** One alert of the history, with the mute menu for editors. */
function HistoryRow({
    projectId,
    alert,
    canManage,
}: {
    projectId: string;
    alert: AlertHistoryRow;
    canManage: boolean;
}) {
    const { t } = useTranslation();
    const dates = useDateFormat();
    const channels = Object.entries(alert.deliveries);

    const mute = (scope: 'rule' | 'issue', duration: string): void =>
        router.post(
            projectsRoutes.alertMutes.store.url(projectId),
            { alert_id: alert.id, scope, duration },
            { preserveScroll: true },
        );

    return (
        <TableRow>
            <TableCell className="text-xs whitespace-nowrap tabular-nums">
                {dates.dateTime(alert.created_at)}
            </TableCell>
            <TableCell className="max-w-[36rem]">
                <div className="flex items-center gap-2">
                    <SeverityBadge severity={alert.severity} />
                    <span className="text-sm font-medium">
                        {t(`alerts.eventLabels.${alert.event}`, {
                            defaultValue: alert.event,
                        })}
                    </span>
                    <span className="font-mono text-xs text-muted-foreground">
                        {alert.event}
                    </span>
                </div>
                <div className="truncate text-sm">{alert.summary}</div>
            </TableCell>
            <TableCell>
                <Badge variant={STATUS_VARIANTS[alert.status]}>
                    {t(`alerts.status.${alert.status}`)}
                </Badge>
                <div className="mt-1 text-xs text-muted-foreground">
                    {alert.reason !== null
                        ? t(`alerts.reason.${alert.reason}`)
                        : channels
                              .map(
                                  ([channel, state]) =>
                                      `${t(`alerts.channel.${channel}`)}: ${t(`alerts.delivery.${state}`)}`,
                              )
                              .join(' · ')}
                </div>
            </TableCell>
            {canManage ? (
                <TableCell className="text-right">
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button
                                variant="ghost"
                                size="icon"
                                aria-label={t('alerts.muteMenu')}
                            >
                                <MoreHorizontal />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            {(alert.has_subject
                                ? (['rule', 'issue'] as const)
                                : (['rule'] as const)
                            ).map((scope, index) => (
                                <DropdownMenuGroup key={scope}>
                                    {index > 0 ? (
                                        <DropdownMenuSeparator />
                                    ) : null}
                                    <DropdownMenuLabel>
                                        {t(`alerts.mute.${scope}`)}
                                    </DropdownMenuLabel>
                                    {DURATIONS.map((duration) => (
                                        <DropdownMenuItem
                                            key={duration}
                                            onSelect={() =>
                                                mute(scope, duration)
                                            }
                                        >
                                            <BellOff />
                                            {t(`alerts.duration.${duration}`)}
                                        </DropdownMenuItem>
                                    ))}
                                </DropdownMenuGroup>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>
                </TableCell>
            ) : null}
        </TableRow>
    );
}

/** When a window applies, in words: its dates, or its weekdays, start and length. */
function WindowSchedule({ window }: { window: MaintenanceWindowRow }) {
    const { t } = useTranslation();
    const dates = useDateFormat();

    if (window.recurrence === 'once') {
        return (
            <>
                {dates.dateTime(window.starts_at ?? '')} –{' '}
                {dates.dateTime(window.ends_at ?? '')}
            </>
        );
    }

    return (
        <>
            {window.weekdays
                .map((day) => t(`alerts.weekdays.${day}`))
                .join(', ')}{' '}
            · {window.start_time} ·{' '}
            {t('alerts.minutes', { count: window.duration_minutes ?? 0 })} ·{' '}
            {window.timezone}
        </>
    );
}

/**
 * Drawer form for a new maintenance window: one-off (local start and end) or weekly (weekdays,
 * local start time, length), both in a timezone, the browser's by default.
 */
function MaintenanceWindowDrawer({
    projectId,
    onDone,
}: {
    projectId: string;
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const form = useForm({
        name: '',
        recurrence: 'once' as 'once' | 'weekly',
        timezone: browserTimezone(),
        starts_at: '',
        ends_at: '',
        weekdays: [] as number[],
        start_time: '02:00',
        duration_minutes: '60',
    });

    const timezoneOptions = useMemo(
        () =>
            timezoneComboboxOptions(
                Intl.supportedValuesOf('timeZone'),
                form.data.timezone,
            ),
        [form.data.timezone],
    );

    const submit = (): void => {
        form.post(projectsRoutes.maintenanceWindows.store.url(projectId), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onDone();
            },
        });
    };

    return (
        <DrawerContent>
            <DrawerHeader>
                <DrawerTitle>{t('alerts.addWindow')}</DrawerTitle>
                <DrawerDescription>
                    {t('alerts.windowFormDescription')}
                </DrawerDescription>
            </DrawerHeader>
            <form
                className="flex min-h-0 flex-1 flex-col overflow-hidden"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();

                    // An invalid typed date-time stays in the picker with its error.
                    if (!hasInvalidDateDraft(event.currentTarget)) {
                        submit();
                    }
                }}
            >
                <FormValidationFocus
                    errors={form.errors}
                    isProcessing={form.processing}
                    summary={t('a11y.fixHighlightedFields')}
                />
                <DrawerBody>
                    <FieldGroup className="gap-4">
                        <Field
                            data-invalid={form.errors.name ? true : undefined}
                        >
                            <FieldLabel htmlFor="window_name">
                                {t('common.name')}
                            </FieldLabel>
                            <Input
                                id="window_name"
                                value={form.data.name}
                                maxLength={100}
                                required
                                onChange={(event) =>
                                    form.setData('name', event.target.value)
                                }
                                aria-invalid={
                                    form.errors.name ? true : undefined
                                }
                            />
                            <FieldError>{form.errors.name}</FieldError>
                        </Field>

                        <Field>
                            <FieldLabel id="window_recurrence_label">
                                {t('alerts.recurrence')}
                            </FieldLabel>
                            <ToggleGroup
                                type="single"
                                variant="outline"
                                value={form.data.recurrence}
                                onValueChange={(value) => {
                                    if (value) {
                                        form.setData(
                                            'recurrence',
                                            value as 'once' | 'weekly',
                                        );
                                    }
                                }}
                                aria-labelledby="window_recurrence_label"
                            >
                                <ToggleGroupItem
                                    value="once"
                                    className="px-2.5"
                                >
                                    {t('alerts.once')}
                                </ToggleGroupItem>
                                <ToggleGroupItem
                                    value="weekly"
                                    className="px-2.5"
                                >
                                    {t('alerts.weekly')}
                                </ToggleGroupItem>
                            </ToggleGroup>
                        </Field>

                        {form.data.recurrence === 'once' ? (
                            <>
                                <DatePicker
                                    label={t('alerts.startsAt')}
                                    hasTime
                                    timeZone={form.data.timezone}
                                    value={form.data.starts_at || null}
                                    error={form.errors.starts_at}
                                    onChange={(value) =>
                                        form.setData('starts_at', value ?? '')
                                    }
                                />
                                <DatePicker
                                    label={t('alerts.endsAt')}
                                    hasTime
                                    timeZone={form.data.timezone}
                                    value={form.data.ends_at || null}
                                    error={form.errors.ends_at}
                                    onChange={(value) =>
                                        form.setData('ends_at', value ?? '')
                                    }
                                />
                            </>
                        ) : (
                            <>
                                <Field
                                    data-invalid={
                                        form.errors.weekdays ? true : undefined
                                    }
                                >
                                    <FieldLabel id="window_weekdays_label">
                                        {t('alerts.weekdaysLabel')}
                                    </FieldLabel>
                                    <div
                                        role="group"
                                        aria-labelledby="window_weekdays_label"
                                        className="flex flex-wrap gap-3"
                                    >
                                        {WEEKDAYS.map((day) => (
                                            <div
                                                key={day}
                                                className="flex items-center gap-2"
                                            >
                                                <Checkbox
                                                    id={`window_weekday_${day}`}
                                                    checked={form.data.weekdays.includes(
                                                        day,
                                                    )}
                                                    onCheckedChange={(
                                                        checked,
                                                    ) =>
                                                        form.setData(
                                                            'weekdays',
                                                            checked === true
                                                                ? [
                                                                      ...form
                                                                          .data
                                                                          .weekdays,
                                                                      day,
                                                                  ]
                                                                : form.data.weekdays.filter(
                                                                      (item) =>
                                                                          item !==
                                                                          day,
                                                                  ),
                                                        )
                                                    }
                                                />
                                                <Label
                                                    htmlFor={`window_weekday_${day}`}
                                                >
                                                    {t(
                                                        `alerts.weekdays.${day}`,
                                                    )}
                                                </Label>
                                            </div>
                                        ))}
                                    </div>
                                    <FieldError>
                                        {form.errors.weekdays}
                                    </FieldError>
                                </Field>
                                <TimePicker
                                    name="start_time"
                                    label={t('alerts.startTime')}
                                    required
                                    value={form.data.start_time}
                                    error={form.errors.start_time}
                                    onChange={(value) =>
                                        form.setData('start_time', value)
                                    }
                                />
                                <Field
                                    data-invalid={Boolean(
                                        form.errors.duration_minutes,
                                    )}
                                >
                                    <FieldLabel htmlFor="window_duration">
                                        {t('alerts.durationMinutes')}
                                    </FieldLabel>
                                    <Input
                                        id="window_duration"
                                        type="number"
                                        min={1}
                                        value={form.data.duration_minutes}
                                        onChange={(event) =>
                                            form.setData(
                                                'duration_minutes',
                                                event.target.value,
                                            )
                                        }
                                        aria-invalid={Boolean(
                                            form.errors.duration_minutes,
                                        )}
                                    />
                                    <FieldError>
                                        {form.errors.duration_minutes}
                                    </FieldError>
                                </Field>
                            </>
                        )}

                        <Field
                            data-invalid={
                                form.errors.timezone ? true : undefined
                            }
                        >
                            <FieldLabel htmlFor="window_timezone">
                                {t('alerts.timezone')}
                            </FieldLabel>
                            <Combobox
                                id="window_timezone"
                                name="timezone"
                                options={timezoneOptions}
                                value={form.data.timezone}
                                onValueChange={(value) =>
                                    form.setData('timezone', value)
                                }
                                required
                                aria-invalid={
                                    form.errors.timezone ? true : undefined
                                }
                                aria-describedby={
                                    form.errors.timezone
                                        ? 'window-timezone-error'
                                        : undefined
                                }
                                className="w-full"
                            />
                            <FieldError id="window-timezone-error">
                                {form.errors.timezone}
                            </FieldError>
                        </Field>
                    </FieldGroup>
                </DrawerBody>
                <DrawerFooter className="flex flex-row justify-end gap-2">
                    <Button type="button" variant="outline" onClick={onDone}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        {t('alerts.addWindow')}
                    </Button>
                </DrawerFooter>
            </form>
        </DrawerContent>
    );
}
