import { Head, useForm } from '@inertiajs/react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
    FieldLegend,
    FieldSet,
} from '@/components/ui/field';
import AuthLayout from '@/layouts/auth-layout';
import { approve, deny } from '@/routes/passport/authorizations';

type AuthorizeProps = {
    authToken: string;
    client: {
        name: string;
        redirectHost: string;
        isNameSelfAsserted: boolean;
        isRedirectLoopback: boolean;
        operatorName?: string;
    };
    options: {
        canGrant: boolean;
        scopes: { value: string; label: string; isGrantable: boolean }[];
    };
};

/** The user explicitly chooses which tool scopes the identified client may use. */
export default function OAuthAuthorize({
    authToken,
    client,
    options,
}: AuthorizeProps) {
    const { t } = useTranslation();
    const scopePrefix = useId();
    const approval = useForm({ auth_token: authToken, scopes: [] as string[] });
    const denial = useForm({ auth_token: authToken });
    const isBusy = approval.processing || denial.processing;
    const canSubmit = options.canGrant && approval.data.scopes.length > 0;
    const heading = t('oauth.authorize.title');

    return (
        <AuthLayout
            title={heading}
            description={t('oauth.authorize.client', {
                name: client.name,
                host: client.redirectHost,
            })}
        >
            <Head title={heading} />
            {client.isNameSelfAsserted && (
                <FieldDescription>
                    {t('oauth.authorize.claimedName')}
                </FieldDescription>
            )}
            {client.operatorName && (
                <p className="text-sm">
                    {t('oauth.authorize.operator', {
                        name: client.operatorName,
                    })}
                </p>
            )}
            {client.isRedirectLoopback && (
                <FieldDescription>
                    {t('oauth.authorize.loopback')}
                </FieldDescription>
            )}

            <form
                aria-label={heading}
                className="grid gap-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (canSubmit) {
                        approval.post(approve.url());
                    }
                }}
            >
                {options.canGrant ? (
                    <FieldSet>
                        <FieldLegend>{t('oauth.authorize.access')}</FieldLegend>
                        <FieldDescription>
                            {t('oauth.authorize.read')}
                        </FieldDescription>
                        <FieldGroup>
                            {options.scopes.map((scope) => {
                                const scopeInputId = scopePrefix + scope.value;

                                return (
                                    <Field
                                        key={scope.value}
                                        orientation="horizontal"
                                    >
                                        <Checkbox
                                            id={scopeInputId}
                                            disabled={
                                                !scope.isGrantable || isBusy
                                            }
                                            checked={approval.data.scopes.includes(
                                                scope.value,
                                            )}
                                            onCheckedChange={(checked) =>
                                                approval.setData(
                                                    'scopes',
                                                    checked === true
                                                        ? [
                                                              ...approval.data
                                                                  .scopes,
                                                              scope.value,
                                                          ]
                                                        : approval.data.scopes.filter(
                                                              (selected) =>
                                                                  selected !==
                                                                  scope.value,
                                                          ),
                                                )
                                            }
                                        />
                                        <FieldLabel htmlFor={scopeInputId}>
                                            {scope.label}
                                        </FieldLabel>
                                    </Field>
                                );
                            })}
                        </FieldGroup>
                    </FieldSet>
                ) : (
                    <FieldDescription>
                        {t('oauth.authorize.unavailable')}
                    </FieldDescription>
                )}

                <FieldError
                    errors={Object.values(approval.errors).map((message) => ({
                        message,
                    }))}
                />

                <div className="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={isBusy}
                        onClick={() => denial.delete(deny.url())}
                    >
                        {t('oauth.authorize.deny')}
                    </Button>
                    <Button type="submit" disabled={isBusy || !canSubmit}>
                        {t('oauth.authorize.approve')}
                    </Button>
                </div>
            </form>
        </AuthLayout>
    );
}
