import { Head, router } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import { SettingsFormActions } from '@/components/settings-form-actions';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldLabel,
} from '@/components/ui/field';
import { useSettingsRevision } from '@/hooks/use-settings-revision';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import aiTools from '@/routes/ai-tools';
import type { BreadcrumbItem } from '@/types';
import { edit as editProfile } from '@/routes/profile';

type ToolRow = {
    name: string;
    kind: 'read' | 'write';
    description: string;
};

/**
 * AI → Tools: which read and write tools the assistant and MCP may use (#320).
 */
export default function AiToolsSettingsPage({
    enabledTools,
    tools,
}: {
    enabledTools: string[];
    tools: ToolRow[];
}) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.tools');
    const [selected, setSelected] = useState<string[]>(enabledTools);
    const [saving, setSaving] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);

    useEffect(() => {
        if (!recentlySuccessful) {
            return;
        }

        const timeoutId = window.setTimeout(
            () => setRecentlySuccessful(false),
            2000,
        );

        return () => window.clearTimeout(timeoutId);
    }, [recentlySuccessful]);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('settingsNavigation.title'), href: editProfile() },
        { title, href: aiTools.edit.url() },
    ];

    const selectedSet = useMemo(() => new Set(selected), [selected]);

    const toggle = (name: string, isChecked: boolean): void => {
        setSelected((previous) => {
            if (isChecked) {
                return previous.includes(name) ? previous : [...previous, name];
            }

            return previous.filter((item) => item !== name);
        });
    };

    const { revision } = useSettingsRevision();

    const save = (): void => {
        setSaving(true);
        router.put(
            aiTools.update.url(),
            { tools: selected, settings_revision: revision },
            {
                preserveScroll: true,
                onSuccess: () => setRecentlySuccessful(true),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />
            <SettingsLayout>
                <form
                    className="space-y-6"
                    onSubmit={(event) => {
                        event.preventDefault();
                        save();
                    }}
                >
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.ai.toolsDescription')}
                    />

                    <div className="space-y-3">
                        {tools.map((tool) => (
                            <Field
                                key={tool.name}
                                orientation="horizontal"
                                className="rounded-md border border-border p-3"
                                data-test={`ai-tool-${tool.name}`}
                            >
                                <Checkbox
                                    id={`tool-${tool.name}`}
                                    checked={selectedSet.has(tool.name)}
                                    onCheckedChange={(value) =>
                                        toggle(tool.name, value === true)
                                    }
                                />
                                <FieldContent>
                                    <FieldLabel htmlFor={`tool-${tool.name}`}>
                                        {tool.name}
                                        <span className="text-xs font-normal text-muted-foreground">
                                            (
                                            {t(`settings.ai.kind.${tool.kind}`)}
                                            )
                                        </span>
                                    </FieldLabel>
                                    <FieldDescription>
                                        {tool.description}
                                    </FieldDescription>
                                </FieldContent>
                            </Field>
                        ))}
                    </div>

                    <SettingsFormActions
                        processing={saving}
                        recentlySuccessful={recentlySuccessful}
                        data-test="ai-settings-save"
                    />
                </form>
            </SettingsLayout>
        </AppLayout>
    );
}
