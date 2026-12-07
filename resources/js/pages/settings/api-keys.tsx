import type { InertiaFormProps } from '@inertiajs/react';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import type { ColumnDef } from '@tanstack/react-table';
import type { MouseEvent, MutableRefObject } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { ApiKeyEffectiveAccessPreview } from '@/components/api-keys/api-key-effective-access';
import { ApiKeyForm } from '@/components/api-keys/api-key-form';
import type { ApiKeyFormValues } from '@/components/api-keys/api-key-form';
import {
    ApiKeyRevokeDialog,
    ApiKeyRowActions,
    useApiKeyColumns,
} from '@/components/api-keys/api-key-list-row';
import type { ApiKeyListRow } from '@/components/api-keys/api-key-list-row';
import type { ApiKeyScopeResource } from '@/components/api-keys/api-key-scope-picker';
import { ApiKeySecretDialog } from '@/components/api-keys/api-key-secret-dialog';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { FormFooterActions } from '@/components/form-footer-actions';
import { UnsavedChangesGuard } from '@/components/unsaved-changes-guard';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { apiKeyStatus } from '@/lib/api-key-scopes';
import { normalizePaginated } from '@/lib/pagination';
import { filterValuesToParams } from '@/lib/filter-bar';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import type { LaravelPaginated } from '@/lib/pagination';
import apiKeysRoutes from '@/routes/api-keys';
import { edit as editProfile } from '@/routes/profile';
import type { BreadcrumbItem, Paginated } from '@/types';

type ApiKeyRow = ApiKeyListRow & {
    id: number;
    previous_key_valid_until: string | null;
};

type ApiKeyExpiryDays = { default: number; maximum: number };

/** A new key reads by default; writing is an explicit choice (#320). */
const DEFAULT_SCOPE = 'projects:read';

const EMPTY_FORM: ApiKeyFormValues = {
    name: '',
    scopes: [],
    expires_at: '',
    ip_allowlist: '',
    rate_limit_per_minute: '',
};

/** Convert an expiry instant to a minute-precision value in the device's timezone. */
function expiryWallTime(timestamp: number): string {
    const expiresAt = new Date(timestamp);
    const offsetMilliseconds = expiresAt.getTimezoneOffset() * 60_000;

    return new Date(timestamp - offsetMilliseconds).toISOString().slice(0, 16);
}

/** Base the form's default and bounds on the instant the dialog opens. */
function expiryWindow(expiryDays: ApiKeyExpiryDays) {
    const now = Date.now();
    const dayMilliseconds = 24 * 60 * 60 * 1_000;
    const defaultDays = Math.min(expiryDays.default, expiryDays.maximum);

    return {
        defaultExpiry: expiryWallTime(now + defaultDays * dayMilliseconds),
        min: expiryWallTime(now + 60_000),
        max: expiryWallTime(now + expiryDays.maximum * dayMilliseconds),
    };
}

/**
 * The expiry picker returns wall time in the browser's timezone.
 * Displayed times (rotation grace) use the profile timezone (`auth.user.timezone`).
 * Send ISO 8601 with the browser's offset so a 09:30 pick stays 09:30 in that zone.
 */
function datetimeLocalToIsoWithOffset(value: string): string {
    const localDate = new Date(value);
    const offsetMinutes = -localDate.getTimezoneOffset();
    const sign = offsetMinutes >= 0 ? '+' : '-';
    const absoluteMinutes = Math.abs(offsetMinutes);
    const offsetHours = String(Math.floor(absoluteMinutes / 60)).padStart(
        2,
        '0',
    );
    const offsetMins = String(absoluteMinutes % 60).padStart(2, '0');
    const pad = (part: number): string => String(part).padStart(2, '0');

    return (
        `${localDate.getFullYear()}-${pad(localDate.getMonth() + 1)}-${pad(localDate.getDate())}` +
        `T${pad(localDate.getHours())}:${pad(localDate.getMinutes())}:${pad(localDate.getSeconds())}` +
        `${sign}${offsetHours}:${offsetMins}`
    );
}

/** The request payload: empty restrictions become null, the allowlist a list of addresses. */
function toApiKeyPayload(values: ApiKeyFormValues) {
    const ipAddresses = values.ip_allowlist
        .split(/[\s,]+/)
        .filter((ipAddress) => ipAddress !== '');

    return {
        name: values.name,
        scopes: values.scopes,
        expires_at:
            values.expires_at === ''
                ? null
                : datetimeLocalToIsoWithOffset(values.expires_at),
        ip_allowlist: ipAddresses.length === 0 ? null : ipAddresses,
        rate_limit_per_minute:
            values.rate_limit_per_minute === ''
                ? null
                : Number(values.rate_limit_per_minute),
    };
}

type IssuedApiKey = {
    secret: string;
    name: string;
    reason: 'created' | 'rotated';
    previous_key_valid_until: string | null;
};

/**
 * The trashed filter of the API keys list: Active (revoked hidden) by default, Trashed or All.
 * Revoked keys count as trashed: they stay in the database but are hidden unless the filter
 * asks for them. Extracted into its own function so the page component stays under the
 * per-function line limit (#623).
 */
function apiKeyTrashedFilters({
    t,
}: {
    t: ReturnType<typeof useTranslation>['t'];
}): FilterDefinition[] {
    return [
        {
            key: 'trashed',
            label: t('settings.apiKeys.filters.trashed'),
            type: 'select',
            defaultValue: 'active',
            options: [
                {
                    value: 'active',
                    label: t('settings.apiKeys.filters.active'),
                },
                {
                    value: 'trashed',
                    label: t('settings.apiKeys.filters.trashed'),
                },
                { value: 'all', label: t('settings.apiKeys.filters.all') },
            ],
        },
    ];
}

/** Show each resource with the actions the signed-in user can grant. */
function apiKeyResources(
    scopes: string[],
    t: ReturnType<typeof useTranslation>['t'],
): ApiKeyScopeResource[] {
    const labels = {
        projects: t('settings.apiKeys.resources.projects'),
        reports: t('settings.apiKeys.resources.reports'),
        exceptions: t('settings.apiKeys.resources.exceptions'),
        findings: t('settings.apiKeys.resources.findings'),
        runtime: t('settings.apiKeys.resources.runtime'),
        alerts: t('settings.apiKeys.resources.alerts'),
        'maintenance-windows': t(
            'settings.apiKeys.resources.maintenanceWindows',
        ),
    };

    return Object.entries(labels).map(([resource, label]) => ({
        resource,
        label,
        availableActions: (['read', 'write'] as const).filter((action) =>
            scopes.includes(`${resource}:${action}`),
        ),
    }));
}

/**
 * The list view of the API keys page: the FilterBar plus the table or its empty state.
 * Extracted into its own component so the page stays under the per-function line limit (#623).
 */

type ApiKeyCreateDrawerProps = {
    form: InertiaFormProps<ApiKeyFormValues>;
    isOpen: boolean;
    hasGrantableScopes: boolean;
    expiryDays: ApiKeyExpiryDays;
    expiryBounds: { min?: string; max?: string };
    resources: ApiKeyScopeResource[];
    ipAllowlistError: string | undefined;
    returnFocusRef: MutableRefObject<HTMLElement | null>;
    secretReturnFocusRef: MutableRefObject<HTMLElement | null>;
    onOpenChange: (isOpen: boolean) => void;
    onSubmit: () => void;
};

/** Create drawer with unsaved-changes confirmation on Esc, Cancel and dismiss. */
function ApiKeyCreateDrawer({
    form,
    isOpen,
    hasGrantableScopes,
    expiryDays,
    expiryBounds,
    resources,
    ipAllowlistError,
    returnFocusRef,
    secretReturnFocusRef,
    onOpenChange,
    onSubmit,
}: ApiKeyCreateDrawerProps) {
    const { t } = useTranslation();
    const query = new URLSearchParams();

    for (const scope of form.data.scopes) {
        query.append('scopes[]', scope);
    }

    return (
        <UnsavedChangesGuard
            isDirty={form.isDirty}
            onDiscard={() => form.reset()}
        >
            {(confirmLeave) => (
                <Drawer
                    direction="right"
                    open={isOpen && hasGrantableScopes}
                    onOpenChange={(open) => {
                        if (open) {
                            onOpenChange(true);

                            return;
                        }

                        if (form.processing) {
                            return;
                        }

                        confirmLeave(() => onOpenChange(false));
                    }}
                >
                    <DrawerContent
                        className="sm:max-w-lg"
                        data-test="api-key-create-dialog"
                        onCloseAutoFocus={(event) => {
                            const opener = returnFocusRef.current;
                            returnFocusRef.current = null;

                            // After a create the secret dialog takes focus; it returns it on close.
                            if (secretReturnFocusRef.current !== null) {
                                event.preventDefault();

                                return;
                            }

                            if (opener?.isConnected) {
                                event.preventDefault();
                                opener.focus();
                            }
                        }}
                    >
                        <DrawerHeader>
                            <DrawerTitle>
                                {t('settings.apiKeys.create')}
                            </DrawerTitle>
                            <DrawerDescription>
                                {t('settings.apiKeys.createDescription', {
                                    maximum: expiryDays.maximum,
                                })}
                            </DrawerDescription>
                        </DrawerHeader>

                        <DrawerBody>
                            <ApiKeyForm
                                id="api-key-create-form"
                                values={form.data}
                                onFieldChange={form.setData}
                                errors={{
                                    ...form.errors,
                                    ip_allowlist: ipAllowlistError,
                                }}
                                resources={resources}
                                expiry={{
                                    isRequired: true,
                                    ...expiryBounds,
                                }}
                                isProcessing={form.processing}
                                afterPermissions={
                                    <ApiKeyEffectiveAccessPreview
                                        url={`${apiKeysRoutes.effectiveAccess.url()}?${query}`}
                                    />
                                }
                                onSubmit={onSubmit}
                            />
                        </DrawerBody>

                        <DrawerFooter>
                            <FormFooterActions
                                primaryLabel={t('settings.apiKeys.create')}
                                primaryIcon={<KeyRound className="size-4" />}
                                primaryType="submit"
                                primaryForm="api-key-create-form"
                                isProcessing={form.processing}
                                onCancel={() =>
                                    confirmLeave(() => onOpenChange(false))
                                }
                                data-test="api-key-create"
                                primaryDataTest="api-key-create-submit"
                            />
                        </DrawerFooter>
                    </DrawerContent>
                </Drawer>
            )}
        </UnsavedChangesGuard>
    );
}

function ApiKeysList({
    columns,
    rows,
    apiKeys,
    search,
    setSearch,
    trashedFilters,
    filterValues,
    visitFilters,
    isFirstUse,
    isListEmpty,
    openCreate,
}: {
    columns: ColumnDef<ApiKeyRow>[];
    rows: ApiKeyRow[];
    apiKeys: Paginated<ApiKeyRow>;
    search: string;
    setSearch: (value: string) => void;
    trashedFilters: FilterDefinition[];
    filterValues: FilterValues;
    visitFilters: (params: Record<string, string | null>) => void;
    isFirstUse: boolean;
    isListEmpty: boolean;
    openCreate?: (event: MouseEvent<HTMLButtonElement>) => void;
}) {
    const { t } = useTranslation();

    return (
        <>
            <FilterBar
                search={search}
                onSearchChange={setSearch}
                searchPlaceholder={t(
                    'settings.apiKeys.filters.searchPlaceholder',
                )}
                filters={trashedFilters}
                values={filterValues}
                isDisabled={isFirstUse}
                onValuesChange={(values) =>
                    visitFilters(filterValuesToParams(trashedFilters, values))
                }
            />
            {isFirstUse ? (
                <PageEmptyState
                    icon={KeyRound}
                    title={t('settings.apiKeys.empty.title')}
                    description={t(
                        openCreate
                            ? 'settings.apiKeys.empty.description'
                            : 'settings.apiKeys.noGrantableScopes',
                    )}
                    action={
                        openCreate && (
                            <Button type="button" onClick={openCreate}>
                                <KeyRound className="size-4" />
                                {t('settings.apiKeys.create')}
                            </Button>
                        )
                    }
                    compact
                />
            ) : isListEmpty ? (
                <FilterBarNoResults
                    onClearAll={() => {
                        setSearch('');
                        visitFilters(
                            filterValuesToParams(trashedFilters, {
                                trashed: 'active',
                            }),
                        );
                    }}
                />
            ) : (
                <DataTable
                    columns={columns}
                    data={rows}
                    getRowId={(key) => String(key.id)}
                    pagination={apiKeys}
                    columnPinning={{ left: ['name'], right: ['actions'] }}
                />
            )}
        </>
    );
}

/**
 * Settings → API keys (#315, #364), built from the app-ui api-key items (docs/api-keys.md):
 * the signed-in user's own keys, since a key acts as its owner and there is no owner to pick.
 * A new or rotated secret arrives once as Inertia flash (`issuedApiKey`, stripped from
 * history.state); React copies it into local state and drops it on acknowledge.
 */
export default function ApiKeysSettingsPage({
    apiKeys: apiKeysProp,
    scopes,
    expiryDays,
    filters = {},
}: {
    apiKeys: LaravelPaginated<ApiKeyRow> | Paginated<ApiKeyRow>;
    /** The scopes the signed-in user may grant (`ApiKeyScopeEnum::scopesCreatorMayGrant`). */
    scopes: string[];
    expiryDays: ApiKeyExpiryDays;
    /** Normalized list filters from the server (`trashed`, `search`, `totalKeys`). */
    filters?: {
        search?: string;
        trashed?: 'active' | 'trashed' | 'all';
        totalKeys?: number;
    };
}) {
    const { t, i18n } = useTranslation();
    const { auth } = usePage().props;
    const { flash } = usePage();
    const userTimezone = auth.user?.timezone ?? 'UTC';
    const apiKeys = normalizePaginated(apiKeysProp);
    const rows = apiKeys.data;
    const [isCreateOpen, setCreateOpen] = useState(false);
    const [expiryBounds, setExpiryBounds] = useState<{
        min?: string;
        max?: string;
    }>({});
    const [issuedApiKey, setIssuedApiKey] = useState<IssuedApiKey | null>(null);
    const [pendingRevokeKey, setPendingRevokeKey] = useState<ApiKeyRow | null>(
        null,
    );
    const [isRevoking, setRevoking] = useState(false);
    const [search, setSearch] = useState(filters.search ?? '');
    const form = useForm<ApiKeyFormValues>(EMPTY_FORM);
    const hasGrantableScopes = scopes.length > 0;

    /** Default 'Active' hides revoked keys; only 'All' shows them again. */
    const trashedFilters = apiKeyTrashedFilters({ t });

    const filterValues: FilterValues = useMemo(
        () => ({
            trashed: filters.trashed ?? 'active',
        }),
        [filters.trashed],
    );

    const visitFilters = useFilterBarVisit({ only: ['apiKeys'] });

    const isListEmpty = rows.length === 0;
    // First use: the user has never created a key, so no filter can change the empty result.
    // The bar stays (it never disappears) and every control is aria-disabled above the empty
    // state. When keys exist but a filter matches nothing, the bar keeps every control enabled
    // and FilterBarNoResults takes the table's place instead.
    const isFirstUse = filters.totalKeys === 0 && search === '';

    useEffect(() => {
        if (flash.issuedApiKey) {
            setIssuedApiKey(flash.issuedApiKey);
        }
    }, [flash.issuedApiKey]);

    const secret = issuedApiKey?.secret ?? null;

    const canRotateRow = (row: ApiKeyRow): boolean =>
        row.scopes.every((scope) => scopes.includes(scope));

    const resources = useMemo(() => apiKeyResources(scopes, t), [t, scopes]);

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            { title: t('settingsNavigation.title'), href: editProfile() },
            {
                title: t('settingsNavigation.items.api-keys'),
                href: apiKeysRoutes.index.url(),
            },
        ],
        [t],
    );

    // The dialog opens from a plain button, so Radix has no trigger to refocus on close (#422).
    // The opener is the clicked button itself (Safari does not focus buttons on click); after a
    // key is created, focus goes back there only when its one-time secret dialog closes.
    const returnFocusRef = useRef<HTMLElement | null>(null);
    const secretReturnFocusRef = useRef<HTMLElement | null>(null);
    const headerCreateRef = useRef<HTMLButtonElement>(null);

    const openCreate = (event: MouseEvent<HTMLButtonElement>): void => {
        returnFocusRef.current = event.currentTarget;
        const { defaultExpiry, ...bounds } = expiryWindow(expiryDays);
        setExpiryBounds(bounds);
        const seeded = {
            ...EMPTY_FORM,
            scopes: scopes.includes(DEFAULT_SCOPE) ? [DEFAULT_SCOPE] : [],
            expires_at: defaultExpiry,
        };
        form.setDefaults(seeded);
        form.setData(seeded);
        form.clearErrors();
        setCreateOpen(true);
    };

    const submit = (): void => {
        if (!hasGrantableScopes) {
            return;
        }

        form.transform(toApiKeyPayload);
        form.post(apiKeysRoutes.store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                secretReturnFocusRef.current = returnFocusRef.current;
                returnFocusRef.current = null;
                setCreateOpen(false);
            },
        });
    };

    const rotate = (row: ApiKeyRow): void => {
        router.post(
            apiKeysRoutes.rotate.url(row.id),
            {},
            { preserveScroll: true },
        );
    };

    const columns = useApiKeyColumns<ApiKeyRow>({
        onRotate: rotate,
        onRevoke: setPendingRevokeKey,
        timeZone: userTimezone,
    }).map((column) => {
        if (column.id !== 'actions') {
            return column;
        }

        return {
            ...column,
            cell: ({ row }: { row: { original: ApiKeyRow } }) => (
                <ApiKeyRowActions
                    keyName={row.original.name}
                    status={apiKeyStatus(row.original, new Date())}
                    onRotate={
                        canRotateRow(row.original)
                            ? () => rotate(row.original)
                            : undefined
                    }
                    onRevoke={() => setPendingRevokeKey(row.original)}
                />
            ),
        };
    });

    // A rejected address comes back per entry (`ip_allowlist.0`); the form shows it on the field.
    const ipAllowlistError = Object.entries(form.errors).find(([field]) =>
        field.startsWith('ip_allowlist'),
    )?.[1];

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                hasGrantableScopes && (
                    <Button
                        ref={headerCreateRef}
                        type="button"
                        data-test="api-key-create-open"
                        onClick={openCreate}
                    >
                        <KeyRound className="mr-1 size-4" />
                        {t('settings.apiKeys.create')}
                    </Button>
                )
            }
        >
            <Head title={t('settingsNavigation.items.api-keys')} />

            <SettingsLayout wide>
                <div className="flex w-full flex-col gap-6">
                    <Heading
                        variant="small"
                        title={t('settingsNavigation.items.api-keys')}
                        description={t(
                            !hasGrantableScopes && !isFirstUse
                                ? 'settings.apiKeys.noGrantableScopes'
                                : 'settings.apiKeys.description',
                        )}
                    />

                    <ApiKeysList
                        columns={columns}
                        rows={rows}
                        apiKeys={apiKeys}
                        search={search}
                        setSearch={setSearch}
                        trashedFilters={trashedFilters}
                        filterValues={filterValues}
                        visitFilters={visitFilters}
                        isFirstUse={isFirstUse}
                        isListEmpty={isListEmpty}
                        openCreate={hasGrantableScopes ? openCreate : undefined}
                    />
                </div>
            </SettingsLayout>

            <ApiKeyCreateDrawer
                form={form}
                isOpen={isCreateOpen}
                hasGrantableScopes={hasGrantableScopes}
                expiryDays={expiryDays}
                expiryBounds={expiryBounds}
                resources={resources}
                ipAllowlistError={ipAllowlistError}
                returnFocusRef={returnFocusRef}
                secretReturnFocusRef={secretReturnFocusRef}
                onOpenChange={setCreateOpen}
                onSubmit={submit}
            />

            <ApiKeySecretDialog
                secret={secret}
                keyName={issuedApiKey?.name ?? ''}
                reason={issuedApiKey?.reason ?? 'created'}
                previousSecretValidUntil={
                    issuedApiKey?.previous_key_valid_until
                        ? new Date(
                              issuedApiKey.previous_key_valid_until,
                          ).toLocaleString(i18n.language, {
                              timeZone: userTimezone,
                          })
                        : undefined
                }
                onAcknowledge={() => {
                    setIssuedApiKey(null);
                    router.reload({ only: ['apiKeys'] });

                    // The empty state's button is gone once a key exists: fall back to the header's.
                    const opener = secretReturnFocusRef.current;
                    secretReturnFocusRef.current = null;
                    window.setTimeout(() =>
                        (opener?.isConnected
                            ? opener
                            : headerCreateRef.current
                        )?.focus(),
                    );
                }}
            />

            <ApiKeyRevokeDialog
                keyName={pendingRevokeKey?.name ?? null}
                isRevoking={isRevoking}
                onOpenChange={(open) => {
                    if (!open) {
                        setPendingRevokeKey(null);
                    }
                }}
                onConfirm={() => {
                    if (pendingRevokeKey === null) {
                        return;
                    }

                    setRevoking(true);
                    router.delete(
                        apiKeysRoutes.destroy.url(pendingRevokeKey.id),
                        {
                            preserveScroll: true,
                            onFinish: () => {
                                setRevoking(false);
                                setPendingRevokeKey(null);
                            },
                        },
                    );
                }}
            />
        </AppLayout>
    );
}
