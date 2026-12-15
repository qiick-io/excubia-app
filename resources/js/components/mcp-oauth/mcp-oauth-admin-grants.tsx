import { Link } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import { useEffect, useMemo, useState } from 'react';
import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { StepUpDialog } from '@/components/step-up-dialog';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { FilterValues } from '@/lib/filter-bar';
import { formatNumber } from '@/lib/format';
import {
    mcpOAuthRequest,
    mcpOAuthStepUpTransport,
} from '@/lib/mcp-oauth-requests';
import adminGrants from '@/routes/mcp-oauth/admin/grants';
import { edit as editSecurity } from '@/routes/security';

type Grant = {
    id: string;
    userId: string;
    userName: string | null;
    clientId: string;
    clientName: string | null;
    status: 'active' | 'revoked';
    canRevoke: boolean;
    scopes: string[];
    revocationReason: string | null;
};

type Overview = {
    grants: Grant[];
    total: number;
    pageSize: number;
    counts: { active: number; revoked: number };
};

const publicId = /^[a-f\d]{8}(?:-[a-f\d]{4}){3}-[a-f\d]{12}$/i;

function grantColumns(
    t: TFunction,
    pending: string[],
    isSubmitting: boolean,
    onRevoke: (grant: Grant) => void,
): ColumnDef<Grant>[] {
    return [
        {
            id: 'client',
            header: t('settings.connectedApps.client'),
            meta: { isRowHeader: true },
            cell: ({ row: { original } }) => (
                <div>
                    <p className="font-medium">
                        {original.clientName ??
                            t('settings.connectedApps.unknownClient')}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        {original.clientId}
                    </p>
                </div>
            ),
        },
        {
            id: 'owner',
            header: t('settings.connectedApps.owner'),
            cell: ({ row: { original } }) => (
                <div>
                    <p>{original.userName}</p>
                    <p className="text-xs text-muted-foreground">
                        {original.userId}
                    </p>
                </div>
            ),
        },
        {
            id: 'status',
            header: t('settings.connectedApps.status'),
            cell: ({ row: { original } }) =>
                pending.includes(original.id) &&
                original.status === 'active' ? (
                    <Badge variant="outline">
                        {t('settings.connectedApps.pending')}
                    </Badge>
                ) : (
                    t(`settings.connectedApps.${original.status}`)
                ),
        },
        {
            id: 'reason',
            header: t('settings.connectedApps.reason'),
            cell: ({ row: { original } }) =>
                original.status === 'revoked'
                    ? t(
                          `settings.connectedApps.reasons.${original.revocationReason ?? 'unknown'}`,
                      )
                    : null,
        },
        {
            id: 'actions',
            header: t('users.columns.actions'),
            size: 150,
            meta: {
                headerClassName: 'text-right',
                cellClassName: 'text-right',
            },
            cell: ({ row: { original } }) =>
                original.canRevoke &&
                !pending.includes(original.id) && (
                    <Button
                        variant="outline"
                        type="button"
                        disabled={isSubmitting}
                        onClick={() => {
                            onRevoke(original);
                        }}
                    >
                        {t('settings.connectedApps.revoke')}
                    </Button>
                ),
        },
    ];
}

export function McpOAuthAdminGrants({
    organisation,
}: {
    organisation: string;
}) {
    const { t } = useTranslation();
    const [overview, setOverview] = useState<Overview>();
    const [client, setClient] = useState('');
    const [values, setValues] = useState<FilterValues>({});
    const [page, setPage] = useState(1);
    const [reload, setReload] = useState(0);
    const [listError, setListError] = useState(false);
    const [updateError, setUpdateError] = useState(false);
    const [pending, setPending] = useState<string[]>([]);
    const [target, setTarget] = useState<Grant>();
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [isExpired, setIsExpired] = useState(false);
    const user = typeof values.user === 'string' ? values.user : '';
    const validClient = publicId.test(client.trim()) ? client.trim() : '';
    const validUser = publicId.test(user.trim()) ? user.trim() : '';
    const status = typeof values.status === 'string' ? values.status : '';

    useEffect(() => {
        const controller = new AbortController();
        const query = {
            page,
            ...(validClient && { client: validClient }),
            ...(validUser && { user: validUser }),
            ...(status && { status }),
        };
        void mcpOAuthRequest(adminGrants.index.url(organisation, { query }), {
            signal: controller.signal,
        })
            .then(async (response) => {
                if (!response.ok) throw new Error();
                const next = (await response.json()) as Overview;
                if (!controller.signal.aborted) {
                    setOverview(next);
                    setListError(false);
                    setPending((ids) =>
                        ids.filter(
                            (id) =>
                                !next.grants.some(
                                    (grant) =>
                                        grant.id === id &&
                                        grant.status === 'revoked',
                                ),
                        ),
                    );
                }
            })
            .catch(() => {
                if (!controller.signal.aborted) setListError(true);
            });
        return () => controller.abort();
    }, [organisation, page, reload, status, validClient, validUser]);

    const transport = useMemo(
        () =>
            mcpOAuthStepUpTransport(
                'mcp-oauth.admin-revoke',
                `${organisation}/${target?.id ?? ''}`,
            ),
        [organisation, target?.id],
    );

    function refresh() {
        setReload((count) => count + 1);
    }

    function clearFilters() {
        setValues({});
        setClient('');
        setPage(1);
    }

    async function revoke(grant: Grant, proof?: string) {
        setTarget(undefined);
        setIsSubmitting(true);
        setUpdateError(false);
        try {
            const response = await mcpOAuthRequest(
                adminGrants.destroy.url({
                    organisationId: organisation,
                    grantId: grant.id,
                }),
                {
                    method: 'DELETE',
                    headers: proof ? { 'X-OAuth-Step-Up': proof } : {},
                },
            );
            if (response.status === 423) {
                setIsExpired(true);
                setTarget(grant);
            } else if (response.status === 409) {
                setPending((ids) => [...ids, grant.id]);
                refresh();
            } else if (response.ok) {
                refresh();
            } else {
                setUpdateError(true);
            }
        } catch {
            setUpdateError(true);
        } finally {
            setIsSubmitting(false);
        }
    }

    const columns = grantColumns(t, pending, isSubmitting, (grant) => {
        setIsExpired(false);
        setTarget(grant);
    });

    const lastPage =
        overview === undefined
            ? 1
            : Math.min(Math.ceil(overview.total / overview.pageSize), 1000);
    const invalidFilter =
        (client.trim() && !validClient) || (user.trim() && !validUser);
    const hasPending = overview?.grants.some(
        (grant) => grant.status === 'active' && pending.includes(grant.id),
    );

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p
                    id="oauth-grant-counts"
                    tabIndex={-1}
                    aria-live="polite"
                    className="text-sm text-muted-foreground"
                >
                    {overview &&
                        t('settings.connectedApps.counts', {
                            active: formatNumber(overview.counts.active),
                            revoked: formatNumber(overview.counts.revoked),
                        })}
                </p>
                <Button variant="outline" type="button" onClick={refresh}>
                    {t('settings.connectedApps.refresh')}
                </Button>
            </div>
            <FilterBar
                search={client}
                searchPlaceholder={t('settings.connectedApps.clientId')}
                searchMaxLength={36}
                onSearchChange={(next) => {
                    setClient(next);
                    setPage(1);
                }}
                values={values}
                onValuesChange={(next) => {
                    setValues(next);
                    setPage(1);
                }}
                onClearAll={clearFilters}
                filters={[
                    {
                        key: 'status',
                        label: t('settings.connectedApps.status'),
                        type: 'select',
                        options: [
                            {
                                value: 'active',
                                label: t('settings.connectedApps.active'),
                            },
                            {
                                value: 'revoked',
                                label: t('settings.connectedApps.revoked'),
                            },
                        ],
                    },
                    {
                        key: 'user',
                        label: t('settings.connectedApps.userId'),
                        type: 'text',
                    },
                ]}
            />
            {(listError || updateError || invalidFilter || hasPending) && (
                <Alert>
                    <AlertDescription>
                        {listError && (
                            <p>{t('settings.connectedApps.listError')}</p>
                        )}
                        {updateError && (
                            <p>{t('settings.connectedApps.revokeError')}</p>
                        )}
                        {invalidFilter && (
                            <p>{t('settings.connectedApps.invalidFilter')}</p>
                        )}
                        {hasPending && (
                            <p>
                                {t('settings.connectedApps.pendingDescription')}
                            </p>
                        )}
                    </AlertDescription>
                </Alert>
            )}
            {overview &&
                (overview.grants.length === 0 && page === 1 ? (
                    <FilterBarNoResults onClearAll={clearFilters} />
                ) : (
                    <DataTable
                        columns={columns}
                        data={overview.grants}
                        getRowId={(grant) => grant.id}
                        columnPinning={{ right: ['actions'] }}
                    />
                ))}
            {(page > 1 || lastPage > 1) && (
                <nav
                    aria-label={t('settings.connectedApps.pagination')}
                    className="flex justify-center gap-2"
                >
                    <Button
                        type="button"
                        variant="outline"
                        disabled={page === 1}
                        onClick={() => setPage(page - 1)}
                    >
                        {t('settings.connectedApps.previous')}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={page >= lastPage}
                        onClick={() => setPage(page + 1)}
                    >
                        {t('settings.connectedApps.next')}
                    </Button>
                </nav>
            )}
            <StepUpDialog
                open={target !== undefined}
                expired={isExpired}
                description={t('settings.connectedApps.confirmAdminRevoke', {
                    name: target?.clientName ?? target?.clientId,
                    user: target?.userName ?? target?.userId,
                })}
                recovery={
                    <Link className="underline" href={editSecurity.url()}>
                        {t('stepUp.enrolMethod')}
                    </Link>
                }
                transport={transport}
                returnFocusTargetSelector="#oauth-grant-counts"
                onCancel={() => setTarget(undefined)}
                onConfirmed={({ proof }) => {
                    if (target) void revoke(target, proof);
                }}
            />
        </div>
    );
}
