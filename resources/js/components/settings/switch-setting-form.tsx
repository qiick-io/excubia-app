import { Form } from '@inertiajs/react';
import { useId, useState } from 'react';
import { SettingsFormActions } from '@/components/settings-form-actions';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Switch } from '@/components/ui/switch';
import type { RouteFormDefinition } from '@/wayfinder';

type SwitchSettingFormProps = {
    form: RouteFormDefinition<'post'>;
    isEnabled: boolean;
    label: string;
    description: string;
    'data-test'?: string;
};

/** One instance on/off setting with its own Save (the assistant, self-monitoring). */
export function SwitchSettingForm({
    form,
    isEnabled,
    label,
    description,
    'data-test': dataTest,
}: SwitchSettingFormProps) {
    const [isEnabledSelection, setIsEnabledSelection] = useState(isEnabled);
    const toggleId = useId();
    const descriptionId = useId();

    return (
        <Form
            {...form}
            aria-label={label}
            className="space-y-4"
            transform={() => ({ isEnabled: isEnabledSelection })}
            options={{ preserveScroll: true }}
        >
            {({ errors, processing, recentlySuccessful }) => (
                <>
                    <Field data-invalid={Boolean(errors.isEnabled)}>
                        <div className="flex items-center gap-3">
                            <Switch
                                id={toggleId}
                                checked={isEnabledSelection}
                                onCheckedChange={setIsEnabledSelection}
                                aria-describedby={descriptionId}
                                disabled={processing}
                                data-test={dataTest}
                            />
                            <FieldLabel htmlFor={toggleId}>{label}</FieldLabel>
                        </div>
                        <FieldDescription id={descriptionId}>
                            {description}
                        </FieldDescription>
                        <FieldError>{errors.isEnabled}</FieldError>
                    </Field>
                    <SettingsFormActions
                        processing={processing}
                        recentlySuccessful={recentlySuccessful}
                    />
                </>
            )}
        </Form>
    );
}
