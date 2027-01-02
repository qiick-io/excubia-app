import type { ReactNode } from 'react';
import { createInertiaApp, router } from '@inertiajs/react';
import { AppErrorBoundary } from '@/components/app-error-boundary';
import { FlashToasts } from '@/components/flash-toasts';
import { IdentityConfirmation } from '@/components/identity-confirmation';
import { FocusAfterNavigation } from '@/components/focus-after-navigation';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeAccessibilityPreferences } from '@/hooks/use-accessibility-preferences';
import { initializeTheme } from '@/hooks/use-appearance';
import { identityHttpClient } from '@/lib/identity-confirmation';
import i18n, { initI18n } from '@/lib/i18n';
import { installNonInertiaErrorToast } from '@/lib/non-inertia-error';
import { installPrivateInertiaHistoryGuard } from '@/lib/private-inertia-history';
import { routeProgress } from '@/lib/route-progress';
import { toast } from '@/lib/toast';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

/** Keeps confirmation in the same Inertia page context as the form that requests it. */
function IdentityLayout({ children }: { children: ReactNode }) {
    return (
        <>
            {children}
            <IdentityConfirmation />
        </>
    );
}

// Pages wrap themselves in AppLayout / AuthLayout, as in externa-core.
installPrivateInertiaHistoryGuard(() => router.clearHistory());

// A non-Inertia error response (a proxy error, a plain-text 503) gets a toast instead of Inertia's
// modal. Development keeps the modal for the framework's debug page.
if (!import.meta.env.DEV) {
    installNonInertiaErrorToast(router, () =>
        toast.error(i18n.t('errors.unexpectedResponse'), {
            action: {
                label: i18n.t('errors.tryAgain'),
                onClick: () => window.location.reload(),
            },
        }),
    );
}

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    strictMode: true,
    layout: () => IdentityLayout,
    http: identityHttpClient(),
    withApp(app, { page }) {
        const locale =
            typeof page.props.locale === 'string' ? page.props.locale : 'en';
        initI18n(locale);

        return (
            <AppErrorBoundary>
                <TooltipProvider delayDuration={0}>
                    <FocusAfterNavigation />
                    {/* At the root so auth and error pages show flashed toasts too (#423). */}
                    <FlashToasts />
                    {app}
                    {/* bottom-right: top-right toast was intercepting header Save/Create clicks */}
                    <Toaster
                        position="bottom-right"
                        duration={5000}
                        closeButton
                    />
                </TooltipProvider>
            </AppErrorBoundary>
        );
    },
    progress: routeProgress,
});

initializeTheme();
initializeAccessibilityPreferences();
