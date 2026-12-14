import { useRef } from 'react';
import type { InertiaFormProps } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import type { MutableRefObject } from 'react';
import { useTranslation } from 'react-i18next';
import { ApiKeyEffectiveAccessPreview } from '@/components/api-keys/api-key-effective-access';
import { ApiKeyForm } from '@/components/api-keys/api-key-form';
import type { ApiKeyFormValues } from '@/components/api-keys/api-key-form';
import type { ApiKeyScopeResource } from '@/components/api-keys/api-key-scope-picker';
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
import apiKeysRoutes from '@/routes/api-keys';
import { useFocusFirstInvalid } from '@/hooks/use-focus-first-invalid';

type ApiKeyCreateDrawerProps = {
    form: InertiaFormProps<ApiKeyFormValues>;
    isOpen: boolean;
    hasGrantableScopes: boolean;
    expiryDays: { default: number; maximum: number };
    timeZone: string;
    resources: ApiKeyScopeResource[];
    ipAllowlistError: string | undefined;
    returnFocusRef: MutableRefObject<HTMLElement | null>;
    secretReturnFocusRef: MutableRefObject<HTMLElement | null>;
    onOpenChange: (isOpen: boolean) => void;
    onSubmit: (expiryInstant: Date) => void;
};

/** Create drawer with unsaved-changes confirmation on Esc, Cancel and dismiss. */
export function ApiKeyCreateDrawer({
    form,
    isOpen,
    hasGrantableScopes,
    expiryDays,
    timeZone,
    resources,
    ipAllowlistError,
    returnFocusRef,
    secretReturnFocusRef,
    onOpenChange,
    onSubmit,
}: ApiKeyCreateDrawerProps) {
    const { t } = useTranslation();
    const drawerBodyRef = useRef<HTMLDivElement | null>(null);
    useFocusFirstInvalid(form.errors, {
        rootRef: drawerBodyRef,
        summary: t('a11y.fixHighlightedFields'),
        isProcessing: form.processing,
    });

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
                                {t('apiKeys.form.create')}
                            </DrawerTitle>
                            <DrawerDescription>
                                {t('apiKeys.form.createDescription', {
                                    maximum: expiryDays.maximum,
                                })}
                            </DrawerDescription>
                        </DrawerHeader>

                        <DrawerBody ref={drawerBodyRef}>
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
                                    timeZone,
                                    defaultDays: expiryDays.default,
                                    maximumDays: expiryDays.maximum,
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
                                primaryLabel={t('apiKeys.form.create')}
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
