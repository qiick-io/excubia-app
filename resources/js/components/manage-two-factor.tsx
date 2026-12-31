import { Form, router, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import { Alert, AlertDescription } from '@/components/ui/alert';
import TwoFactorRecoveryCodes from '@/components/two-factor-recovery-codes';
import TwoFactorSetupModal from '@/components/two-factor-setup-modal';
import { Button } from '@/components/ui/button';
import { useTwoFactorAuth } from '@/hooks/use-two-factor-auth';
import { edit as editSecurity } from '@/routes/security';
import { disable, enable } from '@/routes/two-factor';

export type Props = {
    canManageTwoFactor?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
};

/** Manages enrollment and recovery codes from Account Security. */
export default function ManageTwoFactor(props: Props) {
    const { t } = useTranslation();
    const { component } = usePage();
    const requiresConfirmation = props.requiresConfirmation ?? false;
    const twoFactorEnabled = props.twoFactorEnabled ?? false;

    const {
        setupData,
        clearSetupData,
        clearTwoFactorAuthData,
        fetchSetupData,
        recoveryCodesList,
        fetchRecoveryCodes,
        errors,
    } = useTwoFactorAuth();
    const [setupPhase, setSetupPhase] = useState<'enabling' | 'loading' | null>(
        null,
    );
    const [hasSetupError, setHasSetupError] = useState(false);
    // A replacement keeps the current authenticator app until its first code is confirmed.
    const [isReplacing, setIsReplacing] = useState(false);
    const setupRequestRef = useRef<AbortController | null>(null);
    const setupTriggerRef = useRef<HTMLButtonElement>(null);
    const isPreparingSetup = setupPhase !== null;

    const previousTwoFactorEnabled = useRef(twoFactorEnabled);
    const stopPreparingSetup = useCallback((): void => {
        setupRequestRef.current?.abort();
        setupRequestRef.current = null;
        setSetupPhase(null);
    }, []);

    useEffect(() => () => setupRequestRef.current?.abort(), []);

    useEffect(() => {
        if (previousTwoFactorEnabled.current && !twoFactorEnabled) {
            stopPreparingSetup();
            clearTwoFactorAuthData();
            setHasSetupError(false);
        }

        previousTwoFactorEnabled.current = twoFactorEnabled;
    }, [twoFactorEnabled, clearTwoFactorAuthData, stopPreparingSetup]);

    const loadSetup = async (setupRequest: AbortController): Promise<void> => {
        setSetupPhase('loading');
        const result = await fetchSetupData(setupRequest.signal);

        if (setupRequest.signal.aborted) {
            return;
        }

        stopPreparingSetup();

        if (result === 'password-required') {
            // The protected Security page also supplies the return URL after confirmation.
            router.visit(editSecurity(), { replace: true });
        } else if (result === 'failed') {
            setHasSetupError(true);
        }
    };

    const startSetup = (isReplacement: boolean): void => {
        if (setupRequestRef.current) {
            return;
        }

        const setupRequest = new AbortController();
        setupRequestRef.current = setupRequest;
        setSetupPhase('enabling');
        setHasSetupError(false);
        setIsReplacing(isReplacement);
        clearSetupData();
        let shouldLoadSetup = false;

        // Fortify preserves a pending key and recreates it if another tab cleared it.
        router.visit(enable(), {
            data: isReplacement ? { force: true } : {},
            preserveState: true,
            preserveScroll: true,
            onSuccess: (page) => {
                shouldLoadSetup =
                    page.component === component &&
                    (isReplacement ||
                        !requiresConfirmation ||
                        page.props.twoFactorEnabled !== true);
            },
            onFinish: () => {
                if (setupRequest.signal.aborted) {
                    return;
                }

                // Let Inertia finish the visit before starting the cancellable reads.
                if (shouldLoadSetup) {
                    void loadSetup(setupRequest);
                } else {
                    stopPreparingSetup();
                }
            },
        });
    };

    if (!(props.canManageTwoFactor ?? false)) {
        return null;
    }

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.twoFactor.title')}
                description={t('settings.twoFactor.description')}
            />
            {twoFactorEnabled ? (
                <div className="flex flex-col items-start justify-start space-y-4">
                    <p className="text-sm text-muted-foreground">
                        {t('settings.twoFactor.enabledDescription')}
                    </p>

                    <div className="flex gap-2">
                        <Button
                            id="two-factor-setup-trigger"
                            ref={setupTriggerRef}
                            type="button"
                            variant="outline"
                            className="aria-disabled:opacity-50"
                            aria-busy={isPreparingSetup}
                            aria-disabled={isPreparingSetup}
                            onClick={() => startSetup(true)}
                        >
                            {t('settings.twoFactor.replace')}
                        </Button>
                        <Form {...disable.form()}>
                            {({ processing }) => (
                                <Button
                                    variant="destructive"
                                    type="submit"
                                    disabled={processing}
                                >
                                    {t('settings.twoFactor.disable')}
                                </Button>
                            )}
                        </Form>
                    </div>
                    {hasSetupError && (
                        <Alert variant="destructive">
                            <AlertDescription>
                                {t('settings.twoFactor.setup.loadFailed')}
                            </AlertDescription>
                        </Alert>
                    )}

                    <TwoFactorRecoveryCodes
                        recoveryCodesList={recoveryCodesList}
                        fetchRecoveryCodes={fetchRecoveryCodes}
                        errors={errors}
                    />
                </div>
            ) : (
                <div className="flex flex-col items-start justify-start space-y-4">
                    <p className="text-sm text-muted-foreground">
                        {t('settings.twoFactor.disabledDescription')}
                    </p>

                    <div className="flex gap-2">
                        <Button
                            id="two-factor-setup-trigger"
                            ref={setupTriggerRef}
                            type="button"
                            className="aria-disabled:opacity-50"
                            aria-busy={isPreparingSetup}
                            aria-disabled={isPreparingSetup}
                            onClick={() => startSetup(false)}
                        >
                            {t('settings.twoFactor.enable')}
                        </Button>
                        {setupPhase === 'loading' && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => {
                                    stopPreparingSetup();
                                    clearSetupData();
                                    setupTriggerRef.current?.focus();
                                }}
                            >
                                {t('common.cancel')}
                            </Button>
                        )}
                    </div>
                    {hasSetupError && (
                        <Alert variant="destructive">
                            <AlertDescription>
                                {t('settings.twoFactor.setup.loadFailed')}
                            </AlertDescription>
                        </Alert>
                    )}
                </div>
            )}

            <TwoFactorSetupModal
                onClose={clearSetupData}
                requiresConfirmation={requiresConfirmation || isReplacing}
                twoFactorEnabled={twoFactorEnabled && !isReplacing}
                isReplacing={isReplacing}
                setupData={setupData}
            />
        </div>
    );
}
