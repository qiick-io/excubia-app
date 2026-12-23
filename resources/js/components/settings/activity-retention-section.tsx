import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { useDateFormat } from '@/lib/date-format';
import type { ActivityRetention, ProjectSettingsForm } from '@/types';

/** The longest age qiick/laravel-audit accepts (ActivityRetentionService). */
const MAXIMUM_AGE_DAYS = 365000;

type RetentionField =
    | 'activity_keep_latest'
    | 'activity_retention_days'
    | 'activity_max_rows';

type Props = {
    settings: Pick<ProjectSettingsForm, RetentionField>;
    retention: ActivityRetention;
    errors: Partial<Record<RetentionField, string>>;
};

/**
 * Activity log retention fields of the General settings form, with the limits no setting can
 * change, the last purge and whether the purge can run.
 */
export function ActivityRetentionSection({
    settings,
    retention,
    errors,
}: Props) {
    const { t } = useTranslation();
    const dates = useDateFormat();
    const { lastPurge, readiness } = retention;

    const fields = [
        {
            field: 'activity_keep_latest',
            label: t('settings.activityRetention.keepLatest'),
            hint: t('settings.activityRetention.keepLatestHint', {
                days: retention.securityMinimumAgeDays,
            }),
            min: 0,
            max: undefined,
            isRequired: true,
        },
        {
            field: 'activity_retention_days',
            label: t('settings.activityRetention.maximumAge'),
            hint: t('settings.activityRetention.maximumAgeHint', {
                days: retention.minimumAgeDays,
            }),
            min: retention.minimumAgeDays,
            max: MAXIMUM_AGE_DAYS,
            isRequired: true,
        },
        {
            field: 'activity_max_rows',
            label: t('settings.activityRetention.maximumEntries'),
            hint: t('settings.activityRetention.maximumEntriesHint'),
            min: 1,
            max: undefined,
            isRequired: false,
        },
    ] as const;

    const lastPurgeText = (): string => {
        if (lastPurge === null) {
            return t('settings.activityRetention.lastPurgeNone');
        }

        const date = dates.dateTime(lastPurge.at);

        if (!lastPurge.isSuccessful) {
            return t('settings.activityRetention.lastPurgeFailed', { date });
        }

        return t('settings.activityRetention.lastPurgeSucceeded', {
            date,
            deleted: lastPurge.deletedRows ?? '—',
        });
    };

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.activityRetention.title')}
                description={t('settings.activityRetention.description')}
            />

            <FieldGroup className="gap-6">
                {fields.map(({ field, label, hint, min, max, isRequired }) => (
                    <Field
                        key={field}
                        data-invalid={errors[field] ? true : undefined}
                    >
                        <FieldLabel htmlFor={field}>{label}</FieldLabel>
                        <Input
                            id={field}
                            name={field}
                            type="number"
                            min={min}
                            max={max}
                            required={isRequired}
                            defaultValue={settings[field] ?? ''}
                            aria-invalid={errors[field] ? true : undefined}
                            aria-describedby={
                                errors[field]
                                    ? `${field}-error`
                                    : `${field}-hint`
                            }
                        />
                        <FieldDescription id={`${field}-hint`}>
                            {hint}
                        </FieldDescription>
                        <FieldError id={`${field}-error`}>
                            {errors[field]}
                        </FieldError>
                    </Field>
                ))}
            </FieldGroup>

            <dl className="grid gap-4 text-sm">
                <div className="grid gap-1">
                    <dt className="text-muted-foreground">
                        {t('settings.activityRetention.securityMinimum')}
                    </dt>
                    <dd>
                        {t('settings.activityRetention.securityMinimumText', {
                            days: retention.securityMinimumAgeDays,
                            logs: retention.securityLogNames.join(', '),
                        })}
                    </dd>
                </div>
                <div className="grid gap-1">
                    <dt className="text-muted-foreground">
                        {t('settings.activityRetention.legalHolds')}
                    </dt>
                    <dd>{t('settings.activityRetention.legalHoldsText')}</dd>
                </div>
                <div className="grid gap-1">
                    <dt className="text-muted-foreground">
                        {t('settings.activityRetention.lastPurge')}
                    </dt>
                    <dd data-test="activity-retention-last-purge">
                        {lastPurgeText()}
                        {!!lastPurge?.clearedRows && (
                            <p>
                                {t(
                                    'settings.activityRetention.lastPurgeCleared',
                                    { cleared: lastPurge.clearedRows },
                                )}
                            </p>
                        )}
                        {lastPurge?.hasRemainingWork && (
                            <p>
                                {t(
                                    'settings.activityRetention.lastPurgeRemaining',
                                )}
                            </p>
                        )}
                        {lastPurge?.isOverLimit &&
                            !lastPurge.hasRemainingWork && (
                                <p>
                                    {t(
                                        'settings.activityRetention.lastPurgeOverLimit',
                                    )}
                                </p>
                            )}
                    </dd>
                </div>
                <div className="grid gap-1">
                    <dt className="text-muted-foreground">
                        {t('settings.activityRetention.readiness')}
                    </dt>
                    <dd data-test="activity-retention-readiness">
                        {readiness.isReady
                            ? t('settings.activityRetention.readinessReady')
                            : t('settings.activityRetention.readinessFailed')}
                        {readiness.problems.map((problem) => (
                            <p key={problem} className="font-mono break-words">
                                {problem}
                            </p>
                        ))}
                        <p>{t('settings.activityRetention.readinessScope')}</p>
                    </dd>
                </div>
            </dl>
        </div>
    );
}
