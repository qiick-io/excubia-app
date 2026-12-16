import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { canRenderConsentPage } from '../../../../vendor/qiick/laravel-mcp-oauth/resources/js/consent-frame.mjs';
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
import { StepUpDialog } from '@/components/step-up-dialog';
import { Alert, AlertDescription } from '@/components/ui/alert';
import AuthLayout from '@/layouts/auth-layout';
import { apiKeyResources } from '@/lib/api-key-resources';
import { mcpOAuthStepUpTransport } from '@/lib/mcp-oauth-requests';
import { approve, deny } from '@/routes/passport/authorizations';
import { edit as editSecurity } from '@/routes/security';

const CONSENT_PREVIEW_DEBOUNCE_MS = 350;

type AuthorizeProps = {
    authToken: string;
    client: McpOAuthConsentClient;
    requestedProductScopes: string[];
    isApprovalStepUpRequired?: true;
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
    isApprovalStepUpRequired,
    options,
}: AuthorizeProps) {
    const { t } = useTranslation();
    const [canRender, setCanRender] = useState<boolean | null>(null);
    useEffect(() => {
        setCanRender(canRenderConsentPage());
    }, []);
    const [isConfirming, setIsConfirming] = useState(false);
    const [isConfirmationExpired, setIsConfirmationExpired] = useState(false);
    const transport = useMemo(
        () => mcpOAuthStepUpTransport('mcp-oauth.approve', authToken),
        [authToken],
    );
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
    const sensitiveScopes = options.scopes
        .filter((option) => option.isSensitive && scopes.includes(option.value))
        .map((option) => option.value);
    const previewQuery = new URLSearchParams({ organisation });
    scopes.forEach((scope) => previewQuery.append('scopes[]', scope));
    sensitiveScopes.forEach((scope) =>
        previewQuery.append('sensitive_scopes[]', scope),
    );
    const previewUrl =
        options.effectiveAccessUrl && scopes.length > 0 && organisation
            ? `${options.effectiveAccessUrl}?${previewQuery}`
            : null;
    const scopeError =
        approval.errors.scopes ??
        Object.entries(approval.errors).find(
            ([field]) =>
                field.startsWith('scopes.') ||
                field.startsWith('sensitive_scopes'),
        )?.[1];

    const errors: McpOAuthConsentErrors = {
        scopes: scopeError,
        organisation: approval.errors.organisation,
        auth_token: approval.errors.auth_token,
    };

    function submitApproval(proof?: string) {
        approval.transform((choices) => ({
            ...choices,
            auth_token: authToken,
            sensitive_scopes: sensitiveScopes,
        }));
        approval.post(approve.url(), {
            headers: proof ? { 'X-OAuth-Step-Up': proof } : {},
            onHttpException: (response) => {
                if (response.status === 423) {
                    setIsConfirmationExpired(true);
                    setIsConfirming(true);
                    return false;
                }
            },
        });
    }

    return (
        <AuthLayout title={title} description="">
            <Head title={title} />
            {canRender === false && (
                <Alert>
                    <AlertDescription>
                        {t('mcpOAuth.consent.topLevel')}
                    </AlertDescription>
                </Alert>
            )}
            {canRender && (
                <>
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
                                    debounceMilliseconds={
                                        CONSENT_PREVIEW_DEBOUNCE_MS
                                    }
                                />
                            ) : undefined
                        }
                        errors={errors}
                        isProcessing={approval.processing || denial.processing}
                        onApprove={() => {
                            if (isApprovalStepUpRequired) {
                                setIsConfirmationExpired(false);
                                setIsConfirming(true);
                            } else {
                                submitApproval();
                            }
                        }}
                        onDeny={() => {
                            denial.transform(() => ({ auth_token: authToken }));
                            denial.delete(deny.url());
                        }}
                    />
                    <StepUpDialog
                        open={isConfirming}
                        expired={isConfirmationExpired}
                        description={t('mcpOAuth.consent.confirmApproval', {
                            name: client.name,
                        })}
                        recovery={
                            <Link
                                className="underline"
                                href={editSecurity.url()}
                            >
                                {t('stepUp.enrolMethod')}
                            </Link>
                        }
                        transport={transport}
                        onCancel={() => setIsConfirming(false)}
                        onConfirmed={({ proof }) => {
                            setIsConfirming(false);
                            submitApproval(proof);
                        }}
                    />
                </>
            )}
        </AuthLayout>
    );
}
