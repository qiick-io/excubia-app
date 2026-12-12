import { Head, useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { ApiKeyEffectiveAccessPreview } from '@/components/api-keys/api-key-effective-access';
import {
    McpOAuthConsent,
    mcpOAuthConsentDefaultScopes,
    mcpOAuthConsentResources,
} from '@/components/mcp-oauth/mcp-oauth-consent';
import type {
    McpOAuthConsentClient,
    McpOAuthConsentErrors,
    McpOAuthConsentOption,
} from '@/components/mcp-oauth/mcp-oauth-consent';
import AuthLayout from '@/layouts/auth-layout';
import { apiKeyResources } from '@/lib/api-key-resources';
import { approve, deny } from '@/routes/passport/authorizations';

const CONSENT_PREVIEW_DEBOUNCE_MS = 350;

type AuthorizeProps = {
    authToken: string;
    client: McpOAuthConsentClient;
    requestedProductScopes: string[];
    options: {
        canGrant: boolean;
        scopes: McpOAuthConsentOption[];
        organisations: McpOAuthConsentOption[];
        notices: string[];
        workspaceName: string | null;
        effectiveAccessUrl: string | null;
    };
};

/** Connects a client through the package's pending authorization and live preview. */
export default function OAuthAuthorize({
    authToken,
    client,
    requestedProductScopes,
    options,
}: AuthorizeProps) {
    const { t } = useTranslation();
    const initialScopes =
        requestedProductScopes.length === 0
            ? mcpOAuthConsentResources([], options.scopes)
                  .filter(
                      (row) =>
                          row.availableActions?.includes('read') &&
                          !row.disabledActions?.includes('read'),
                  )
                  .map((row) => `${row.resource}:read`)
            : mcpOAuthConsentDefaultScopes(options.scopes);
    const approval = useForm({
        auth_token: authToken,
        scopes: initialScopes,
        organisation:
            options.organisations.length === 1
                ? options.organisations[0].value
                : '',
    });
    const denial = useForm({ auth_token: authToken });
    const title = t('oauth.authorize.title');
    const { scopes, organisation } = approval.data;
    const previewQuery = new URLSearchParams({ organisation });
    scopes.forEach((scope) => previewQuery.append('scopes[]', scope));
    const previewUrl =
        options.effectiveAccessUrl && scopes.length > 0 && organisation
            ? `${options.effectiveAccessUrl}?${previewQuery}`
            : null;
    const scopeError =
        approval.errors.scopes ??
        Object.entries(approval.errors).find(([field]) =>
            field.startsWith('scopes.'),
        )?.[1];

    const errors: McpOAuthConsentErrors = {
        scopes: scopeError,
        organisation: approval.errors.organisation,
        auth_token: approval.errors.auth_token,
    };

    return (
        <AuthLayout title={title} description="">
            <Head title={title} />
            <McpOAuthConsent
                client={client}
                scopeOptions={options.scopes}
                resources={apiKeyResources(scopes, t)}
                organisations={options.organisations}
                workspaceName={options.workspaceName ?? undefined}
                canGrant={options.canGrant}
                notices={options.notices}
                scopes={scopes}
                onScopesChange={(value) => {
                    approval.setData('scopes', value);
                    approval.clearErrors();
                }}
                organisation={organisation}
                onOrganisationChange={(value) => {
                    approval.setData('organisation', value);
                    approval.clearErrors('organisation');
                }}
                effectiveAccess={
                    previewUrl ? (
                        <ApiKeyEffectiveAccessPreview
                            url={previewUrl}
                            debounceMilliseconds={CONSENT_PREVIEW_DEBOUNCE_MS}
                        />
                    ) : undefined
                }
                errors={errors}
                isProcessing={approval.processing || denial.processing}
                onApprove={() => {
                    approval.transform((choices) => ({
                        ...choices,
                        auth_token: authToken,
                    }));
                    approval.post(approve.url());
                }}
                onDeny={() => {
                    denial.transform(() => ({ auth_token: authToken }));
                    denial.delete(deny.url());
                }}
            />
        </AuthLayout>
    );
}
