import { Form, Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import ProjectIntegrationsSettingsController from '@/actions/App/Http/Controllers/Settings/ProjectIntegrationsSettingsController';
import Heading from '@/components/heading';
import { SettingsFormActions } from '@/components/settings-form-actions';
import BooleanField from '@/components/boolean-field';
import AlertFilterFields from '@/components/settings/alert-filter-fields';
import AlertWebhookSigning, {
    AlertWebhookDeliveryStatus,
} from '@/components/settings/alert-webhook-signing';
import { McpOAuthSection } from '@/components/settings/mcp-oauth-section';
import type { AlertWebhookStatus } from '@/components/settings/alert-webhook-signing';
import type {
    AlertFilter,
    AlertFilterProject,
    AlertFilterProjectGroup,
} from '@/components/settings/alert-filter-fields';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editProfile } from '@/routes/profile';
import integrationsRoutes from '@/routes/project/integrations';
import type { BreadcrumbItem } from '@/types';
import { useFocusFirstInvalid } from '@/hooks/use-focus-first-invalid';

type IntegrationsSettings = {
    webhook_url: string | null;
    has_webhook_secret: boolean;
    has_notifier_slack_webhook_url: boolean;
    has_notifier_telegram_bot_token: boolean;
    notifier_telegram_chat_id: string | null;
    channels: Record<Channel, AlertFilter>;
    event_severities: Record<string, string>;
    alert_cache_hit_ratio_below: number | null;
    alert_delivery_failures_enabled: boolean;
    alert_log_spike_per_hour: number | null;
    alert_ai_spend_spike_percent: number | null;
    alert_ai_error_rate_above: number | null;
    alert_billing_webhook_failures_per_hour: number | null;
    alert_billing_payment_failed_enabled: boolean;
    alert_auth_failed_logins_per_hour: number | null;
    alert_scout_index_failures_per_hour: number | null;
    webhook_status: AlertWebhookStatus;
};

type Channel = 'webhook' | 'slack' | 'telegram';

/**
 * Settings → Integrations (#22), copied from externa-core: the signed outbound webhook with
 * its delivery status, then the Slack and Telegram notifiers, each channel with its minimum
 * severity, events and projects; a pointer to the alert emails users set in their profile; the
 * default severity per event; and the optional runtime alert rules (#114). Secrets are
 * write-only: an empty field keeps the stored one. Needs `can-manage-alerts`.
 */
export default function ProjectIntegrationsSettings({
    project,
    events,
    severities,
    projects,
    projectGroups,
    mcpOAuth,
}: {
    project: IntegrationsSettings;
    events: string[];
    severities: string[];
    projects: AlertFilterProject[];
    projectGroups: AlertFilterProjectGroup[];
    mcpOAuth: {
        isEnabled: boolean;
        isCimdEnabled: boolean;
        hasValidIssuer: boolean;
        url: string;
    } | null;
}) {
    const { t } = useTranslation();
    const [form, setForm] = useState({
        webhook_url: project.webhook_url ?? '',
        notifier_slack_webhook_url: '',
        notifier_telegram_bot_token: '',
        notifier_telegram_chat_id: project.notifier_telegram_chat_id ?? '',
        alert_cache_hit_ratio_below: String(
            project.alert_cache_hit_ratio_below ?? '',
        ),
        alert_log_spike_per_hour: String(
            project.alert_log_spike_per_hour ?? '',
        ),
        alert_ai_spend_spike_percent: String(
            project.alert_ai_spend_spike_percent ?? '',
        ),
        alert_ai_error_rate_above: String(
            project.alert_ai_error_rate_above ?? '',
        ),
        alert_billing_webhook_failures_per_hour: String(
            project.alert_billing_webhook_failures_per_hour ?? '',
        ),
        alert_auth_failed_logins_per_hour: String(
            project.alert_auth_failed_logins_per_hour ?? '',
        ),
        alert_scout_index_failures_per_hour: String(
            project.alert_scout_index_failures_per_hour ?? '',
        ),
    });
    const [testing, setTesting] = useState<Channel | null>(null);
    const [channels, setChannels] = useState(project.channels);
    const [eventSeverities, setEventSeverities] = useState(
        project.event_severities,
    );

    const channelFilter = (
        channel: Channel,
        errors: Record<string, string | undefined>,
    ) => (
        <AlertFilterFields
            name={`channels[${channel}]`}
            errorKey={`channels.${channel}`}
            value={channels[channel]}
            onChange={(filter) =>
                setChannels((current) => ({ ...current, [channel]: filter }))
            }
            events={events}
            severities={severities}
            projects={projects}
            projectGroups={projectGroups}
            errors={errors}
        />
    );

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('settingsNavigation.title'), href: editProfile() },
        {
            title: t('settingsNavigation.items.integrations'),
            href: integrationsRoutes.edit.url(),
        },
    ];

    const setValue = (key: keyof typeof form, value: string): void =>
        setForm((current) => ({ ...current, [key]: value }));

    const sendTest = (channel: Channel): void => {
        setTesting(channel);
        router.post(
            integrationsRoutes.test.url(channel),
            {},
            { preserveScroll: true, onFinish: () => setTesting(null) },
        );
    };

    const isSlackConfigured = project.has_notifier_slack_webhook_url;
    const isTelegramConfigured =
        project.has_notifier_telegram_bot_token &&
        Boolean(project.notifier_telegram_chat_id);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settingsNavigation.items.integrations')} />

            <SettingsLayout>
                <Heading
                    variant="small"
                    title={t('settingsNavigation.items.integrations')}
                />
                {mcpOAuth && <McpOAuthSection {...mcpOAuth} />}
                <Form
                    {...ProjectIntegrationsSettingsController.update.form()}
                    options={{ preserveScroll: true }}
                    className="space-y-12"
                    onSuccess={() =>
                        setForm((current) => ({
                            ...current,
                            notifier_slack_webhook_url: '',
                            notifier_telegram_bot_token: '',
                        }))
                    }
                    noValidate
                >
                    {({ processing, recentlySuccessful, errors }) => (                        <>
                            <FocusValidationErrors errors={errors} isProcessing={processing} />
                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t(
                                        'settings.integrations.webhookTitle',
                                    )}
                                    description={t(
                                        'settings.integrations.webhookDescription',
                                    )}
                                />

                                <FieldGroup className="gap-6">
                                    <TextField
                                        name="webhook_url"
                                        type="url"
                                        label={t(
                                            'settings.integrations.webhookUrl',
                                        )}
                                        hint={t(
                                            'settings.integrations.webhookUrlHint',
                                        )}
                                        placeholder={t(
                                            'settings.integrations.webhookUrlPlaceholder',
                                        )}
                                        value={form.webhook_url}
                                        error={errors.webhook_url}
                                        onChange={(value) =>
                                            setValue('webhook_url', value)
                                        }
                                    />

                                    <AlertWebhookSigning
                                        hasSavedUrl={Boolean(
                                            project.webhook_url,
                                        )}
                                        hasSecret={project.has_webhook_secret}
                                    />
                                </FieldGroup>

                                {channelFilter('webhook', errors)}

                                <TestRow
                                    label={t('settings.integrations.sendTest')}
                                    hint={t(
                                        'settings.integrations.sendTestHint',
                                    )}
                                    disabled={
                                        testing !== null ||
                                        !project.webhook_url ||
                                        !project.has_webhook_secret
                                    }
                                    onClick={() => sendTest('webhook')}
                                />

                                <AlertWebhookDeliveryStatus
                                    status={project.webhook_status}
                                />
                            </div>

                            <Separator />

                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t(
                                        'settings.integrations.notifiersTitle',
                                    )}
                                    description={t(
                                        'settings.integrations.notifiersDescription',
                                    )}
                                />

                                <FieldGroup className="gap-6">
                                    <TextField
                                        name="notifier_slack_webhook_url"
                                        type="url"
                                        label={t(
                                            'settings.integrations.slackUrl',
                                        )}
                                        hint={t(
                                            'settings.integrations.slackUrlHint',
                                        )}
                                        placeholder={
                                            project.has_notifier_slack_webhook_url
                                                ? '••••••••'
                                                : 'https://hooks.slack.com/services/…'
                                        }
                                        value={form.notifier_slack_webhook_url}
                                        error={
                                            errors.notifier_slack_webhook_url
                                        }
                                        onChange={(value) =>
                                            setValue(
                                                'notifier_slack_webhook_url',
                                                value,
                                            )
                                        }
                                    />
                                </FieldGroup>

                                {channelFilter('slack', errors)}

                                <TestRow
                                    label={t(
                                        'settings.integrations.sendTestSlack',
                                    )}
                                    hint={t(
                                        'settings.integrations.sendTestNotifierHint',
                                    )}
                                    disabled={
                                        testing !== null || !isSlackConfigured
                                    }
                                    onClick={() => sendTest('slack')}
                                />

                                <FieldGroup className="gap-6">
                                    <TextField
                                        name="notifier_telegram_bot_token"
                                        type="password"
                                        label={t(
                                            'settings.integrations.telegramToken',
                                        )}
                                        hint={t(
                                            'settings.integrations.telegramTokenHint',
                                        )}
                                        placeholder={
                                            project.has_notifier_telegram_bot_token
                                                ? '••••••••'
                                                : '123456:ABC…'
                                        }
                                        value={form.notifier_telegram_bot_token}
                                        error={
                                            errors.notifier_telegram_bot_token
                                        }
                                        onChange={(value) =>
                                            setValue(
                                                'notifier_telegram_bot_token',
                                                value,
                                            )
                                        }
                                    />
                                    <TextField
                                        name="notifier_telegram_chat_id"
                                        label={t(
                                            'settings.integrations.telegramChatId',
                                        )}
                                        hint={t(
                                            'settings.integrations.telegramChatIdHint',
                                        )}
                                        placeholder={t(
                                            'settings.integrations.telegramChatIdPlaceholder',
                                        )}
                                        value={form.notifier_telegram_chat_id}
                                        error={errors.notifier_telegram_chat_id}
                                        onChange={(value) =>
                                            setValue(
                                                'notifier_telegram_chat_id',
                                                value,
                                            )
                                        }
                                    />
                                </FieldGroup>

                                {channelFilter('telegram', errors)}

                                <TestRow
                                    label={t(
                                        'settings.integrations.sendTestTelegram',
                                    )}
                                    hint={t(
                                        'settings.integrations.sendTestNotifierHint',
                                    )}
                                    disabled={
                                        testing !== null ||
                                        !isTelegramConfigured
                                    }
                                    onClick={() => sendTest('telegram')}
                                />
                            </div>

                            <Separator />

                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t(
                                        'settings.integrations.emailTitle',
                                    )}
                                    description={t(
                                        'settings.integrations.emailDescription',
                                    )}
                                />
                                <Button variant="outline" asChild>
                                    <Link href={editProfile()}>
                                        {t('settings.integrations.emailLink')}
                                    </Link>
                                </Button>
                            </div>

                            <Separator />

                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t(
                                        'settings.integrations.severitiesTitle',
                                    )}
                                    description={t(
                                        'settings.integrations.severitiesDescription',
                                    )}
                                />
                                <div className="grid gap-3">
                                    {Object.entries(eventSeverities).map(
                                        ([event, severity]) => (
                                            <div
                                                key={event}
                                                className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between"
                                            >
                                                <label
                                                    htmlFor={`severity-${event}`}
                                                    className="font-mono text-sm"
                                                >
                                                    {event}
                                                </label>
                                                <input
                                                    type="hidden"
                                                    name={`event_severities[${event}]`}
                                                    value={severity}
                                                />
                                                <Select
                                                    value={severity}
                                                    onValueChange={(value) =>
                                                        setEventSeverities(
                                                            (current) => ({
                                                                ...current,
                                                                [event]: value,
                                                            }),
                                                        )
                                                    }
                                                >
                                                    <SelectTrigger
                                                        id={`severity-${event}`}
                                                        className="w-full sm:w-48"
                                                    >
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {severities.map(
                                                            (option) => (
                                                                <SelectItem
                                                                    key={option}
                                                                    value={
                                                                        option
                                                                    }
                                                                >
                                                                    {t(
                                                                        `report.severity.${option}`,
                                                                    )}
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        ),
                                    )}
                                </div>
                            </div>

                            <Separator />

                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t(
                                        'settings.integrations.runtimeRulesTitle',
                                    )}
                                    description={t(
                                        'settings.integrations.runtimeRulesDescription',
                                    )}
                                />
                                <FieldGroup className="gap-6">
                                    <TextField
                                        name="alert_cache_hit_ratio_below"
                                        type="number"
                                        label={t(
                                            'settings.integrations.cacheHitRatio',
                                        )}
                                        hint={t(
                                            'settings.integrations.cacheHitRatioHint',
                                        )}
                                        placeholder={t(
                                            'settings.integrations.cacheHitRatioPlaceholder',
                                        )}
                                        value={form.alert_cache_hit_ratio_below}
                                        error={
                                            errors.alert_cache_hit_ratio_below
                                        }
                                        onChange={(value) =>
                                            setValue(
                                                'alert_cache_hit_ratio_below',
                                                value,
                                            )
                                        }
                                    />
                                    <TextField
                                        name="alert_log_spike_per_hour"
                                        type="number"
                                        label={t(
                                            'settings.integrations.logSpike',
                                        )}
                                        hint={t(
                                            'settings.integrations.logSpikeHint',
                                        )}
                                        placeholder={t(
                                            'settings.integrations.logSpikePlaceholder',
                                        )}
                                        value={form.alert_log_spike_per_hour}
                                        error={errors.alert_log_spike_per_hour}
                                        onChange={(value) =>
                                            setValue(
                                                'alert_log_spike_per_hour',
                                                value,
                                            )
                                        }
                                    />
                                    <BooleanField
                                        name="alert_delivery_failures_enabled"
                                        label={t(
                                            'settings.integrations.deliveryFailures',
                                        )}
                                        defaultChecked={
                                            project.alert_delivery_failures_enabled
                                        }
                                    />
                                    <TextField
                                        name="alert_billing_webhook_failures_per_hour"
                                        type="number"
                                        label={t(
                                            'settings.integrations.billingWebhookFailures',
                                        )}
                                        hint={t(
                                            'settings.integrations.billingWebhookFailuresHint',
                                        )}
                                        placeholder={t(
                                            'settings.integrations.billingWebhookFailuresPlaceholder',
                                        )}
                                        value={
                                            form.alert_billing_webhook_failures_per_hour
                                        }
                                        error={
                                            errors.alert_billing_webhook_failures_per_hour
                                        }
                                        onChange={(value) =>
                                            setValue(
                                                'alert_billing_webhook_failures_per_hour',
                                                value,
                                            )
                                        }
                                    />
                                    <BooleanField
                                        name="alert_billing_payment_failed_enabled"
                                        label={t(
                                            'settings.integrations.billingPaymentFailures',
                                        )}
                                        defaultChecked={
                                            project.alert_billing_payment_failed_enabled
                                        }
                                    />
                                    <TextField
                                        name="alert_auth_failed_logins_per_hour"
                                        type="number"
                                        label={t(
                                            'settings.integrations.authFailedLogins',
                                        )}
                                        hint={t(
                                            'settings.integrations.authFailedLoginsHint',
                                        )}
                                        placeholder={t(
                                            'settings.integrations.authFailedLoginsPlaceholder',
                                        )}
                                        value={
                                            form.alert_auth_failed_logins_per_hour
                                        }
                                        error={
                                            errors.alert_auth_failed_logins_per_hour
                                        }
                                        onChange={(value) =>
                                            setValue(
                                                'alert_auth_failed_logins_per_hour',
                                                value,
                                            )
                                        }
                                    />
                                    <TextField
                                        name="alert_scout_index_failures_per_hour"
                                        type="number"
                                        label={t(
                                            'settings.integrations.scoutIndexFailures',
                                        )}
                                        hint={t(
                                            'settings.integrations.scoutIndexFailuresHint',
                                        )}
                                        placeholder={t(
                                            'settings.integrations.scoutIndexFailuresPlaceholder',
                                        )}
                                        value={
                                            form.alert_scout_index_failures_per_hour
                                        }
                                        error={
                                            errors.alert_scout_index_failures_per_hour
                                        }
                                        onChange={(value) =>
                                            setValue(
                                                'alert_scout_index_failures_per_hour',
                                                value,
                                            )
                                        }
                                    />
                                </FieldGroup>
                            </div>

                            <Separator />

                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t(
                                        'settings.integrations.aiRulesTitle',
                                    )}
                                    description={t(
                                        'settings.integrations.aiRulesDescription',
                                    )}
                                />
                                <FieldGroup className="gap-6">
                                    <TextField
                                        name="alert_ai_spend_spike_percent"
                                        type="number"
                                        label={t(
                                            'settings.integrations.aiSpendSpike',
                                        )}
                                        hint={t(
                                            'settings.integrations.aiSpendSpikeHint',
                                        )}
                                        placeholder={t(
                                            'settings.integrations.aiSpendSpikePlaceholder',
                                        )}
                                        value={
                                            form.alert_ai_spend_spike_percent
                                        }
                                        error={
                                            errors.alert_ai_spend_spike_percent
                                        }
                                        onChange={(value) =>
                                            setValue(
                                                'alert_ai_spend_spike_percent',
                                                value,
                                            )
                                        }
                                    />
                                    <TextField
                                        name="alert_ai_error_rate_above"
                                        type="number"
                                        label={t(
                                            'settings.integrations.aiErrorRate',
                                        )}
                                        hint={t(
                                            'settings.integrations.aiErrorRateHint',
                                        )}
                                        placeholder={t(
                                            'settings.integrations.aiErrorRatePlaceholder',
                                        )}
                                        value={form.alert_ai_error_rate_above}
                                        error={errors.alert_ai_error_rate_above}
                                        onChange={(value) =>
                                            setValue(
                                                'alert_ai_error_rate_above',
                                                value,
                                            )
                                        }
                                    />
                                </FieldGroup>
                            </div>

                            <SettingsFormActions
                                processing={processing}
                                recentlySuccessful={recentlySuccessful}
                                data-test="project-integrations-save"
                            />
                        </>
                    )}
                </Form>
            </SettingsLayout>
        </AppLayout>
    );
}

/** One text field with its hint and error, as externa-core's integration fields. */
function TextField({
    name,
    label,
    hint,
    value,
    error,
    onChange,
    type = 'text',
    placeholder,
}: {
    name: string;
    label: string;
    hint: string;
    value: string;
    error?: string;
    onChange: (value: string) => void;
    type?: 'text' | 'url' | 'password' | 'number';
    placeholder?: string;
}) {
    const id = name.replaceAll('_', '-');

    return (
        <Field data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor={name}>{label}</FieldLabel>
            <Input
                id={name}
                name={name}
                type={type}
                autoComplete={type === 'password' ? 'new-password' : 'off'}
                value={value}
                onChange={(event) => onChange(event.target.value)}
                placeholder={placeholder}
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? `${id}-error` : `${id}-hint`}
            />
            <FieldDescription id={`${id}-hint`}>{hint}</FieldDescription>
            <FieldError id={`${id}-error`}>{error}</FieldError>
        </Field>
    );
}

/** "Send test" with its hint on one row, as externa-core. */
function TestRow({
    label,
    hint,
    disabled,
    onClick,
}: {
    label: string;
    hint: string;
    disabled: boolean;
    onClick: () => void;
}) {
    return (
        <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
            <Button
                type="button"
                variant="secondary"
                disabled={disabled}
                onClick={onClick}
            >
                {label}
            </Button>
            <p className="text-sm text-muted-foreground">{hint}</p>
        </div>
    );
}

/** Last success / last error of the webhook, as externa-core's delivery cards. */

function FocusValidationErrors({
    errors,
    isProcessing = false,
}: {
    errors: Record<string, unknown>;
    isProcessing?: boolean;
}) {
    const { t } = useTranslation();
    useFocusFirstInvalid(errors, {
        summary: t('a11y.fixHighlightedFields'),
        isProcessing,
    });

    return null;
}

