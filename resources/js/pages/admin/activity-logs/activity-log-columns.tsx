import type { ColumnDef } from '@tanstack/react-table';
import type { ReactElement } from 'react';
import type { useTranslation } from 'react-i18next';
import { dataTableExpandColumn } from '@/components/admin/data-table';
import { TruncatedText } from '@/components/admin/truncated-text';
import { Badge } from '@/components/ui/badge';
import type { useDateFormat } from '@/lib/date-format';
import type { AdminActivityLogRow } from '@/types';

type Translate = ReturnType<typeof useTranslation>['t'];
type Dates = ReturnType<typeof useDateFormat>;

/**
 * Humanises Spatie event names for the action badge and description fallback.
 */
export function eventLabel(
    t: Translate,
    eventName: string | null | undefined,
): string {
    if (!eventName) {
        return '—';
    }

    // An event without its own label still reads as words: `status_changed` → "Status changed".
    const humanized = eventName.replaceAll('_', ' ');

    return t(`activityLog.events.${eventName}`, {
        defaultValue: humanized.charAt(0).toUpperCase() + humanized.slice(1),
    });
}

export function logNameLabel(t: Translate, name: string): string {
    return t(`activityLog.logs.${name}`, { defaultValue: name });
}

function renderChanges(t: Translate, row: AdminActivityLogRow): string {
    const hasChanges = row.changes && Object.keys(row.changes).length > 0;
    const meta = row.properties?.meta ?? {};
    const hasMeta = Object.keys(meta).length > 0;

    if (!hasChanges && !hasMeta) {
        return t('activityLog.noChanges');
    }

    if (hasChanges && hasMeta) {
        return JSON.stringify({ changes: row.changes, meta }, null, 2);
    }

    return JSON.stringify(hasChanges ? row.changes : meta, null, 2);
}

/**
 * Activity log table columns. Kept outside the page component so it stays under
 * the per-function line limit (#669).
 */
export function activityLogColumns({
    t,
    dates,
}: {
    t: Translate;
    dates: Dates;
}): ColumnDef<AdminActivityLogRow>[] {
    return [
        dataTableExpandColumn<AdminActivityLogRow>({
            expandLabel: t('activityLog.expand'),
            collapseLabel: t('activityLog.collapse'),
        }),
        {
            id: 'created_at',
            header: t('activityLog.columns.date'),
            meta: { cellClassName: 'text-sm whitespace-nowrap tabular-nums' },
            cell: ({ row }) => dates.dateTime(row.original.created_at),
        },
        {
            id: 'user',
            header: t('activityLog.columns.user'),
            cell: ({ row }) =>
                row.original.causer ? (
                    <div className="text-sm">
                        <div>{row.original.causer.name}</div>
                        <div className="text-xs text-muted-foreground">
                            {row.original.causer.email}
                        </div>
                    </div>
                ) : (
                    <span className="text-sm text-muted-foreground">
                        {t('activityLog.system')}
                    </span>
                ),
        },
        {
            id: 'action',
            header: t('activityLog.columns.action'),
            cell: ({ row }) => (
                <Badge variant="secondary">
                    {eventLabel(t, row.original.event)}
                </Badge>
            ),
        },
        {
            id: 'description',
            header: t('activityLog.columns.description'),
            meta: { cellClassName: 'max-w-xs text-sm' },
            cell: ({ row }) => {
                const { description, event, log_name } = row.original;

                if (
                    event &&
                    log_name === 'settings' &&
                    description === `settings.${event}`
                ) {
                    return (
                        <TruncatedText
                            text={t(
                                `activityLog.descriptions.settings.${event}`,
                                { defaultValue: eventLabel(t, event) },
                            )}
                        />
                    );
                }

                return (
                    <TruncatedText
                        text={
                            description === event
                                ? eventLabel(t, event)
                                : description || '—'
                        }
                    />
                );
            },
        },
        {
            id: 'subject',
            header: t('activityLog.columns.subject'),
            meta: { cellClassName: 'text-sm' },
            cell: ({ row }) =>
                row.original.subject ? (
                    <>
                        {row.original.subject.type} {row.original.subject.label}
                    </>
                ) : (
                    '—'
                ),
        },
    ];
}

/**
 * Expanded activity row: log channel, IP, and JSON change payload.
 */
export function ActivityLogExpandedRow({
    row,
    t,
}: {
    row: AdminActivityLogRow;
    t: Translate;
}): ReactElement {
    return (
        <div className="space-y-3 py-2">
            <div className="grid gap-2 text-sm sm:grid-cols-2">
                <div>
                    <span className="text-muted-foreground">
                        {t('activityLog.logName')}:
                    </span>{' '}
                    {logNameLabel(t, row.log_name ?? 'default')}
                </div>
                <div>
                    <span className="text-muted-foreground">
                        {t('activityLog.ipAddress')}:
                    </span>{' '}
                    {row.properties.ip ?? '—'}
                </div>
            </div>
            <pre className="overflow-x-auto rounded-md bg-muted p-3 text-xs">
                {renderChanges(t, row)}
            </pre>
        </div>
    );
}
