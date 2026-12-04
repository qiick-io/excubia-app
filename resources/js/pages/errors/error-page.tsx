import { Head, Link, usePage } from '@inertiajs/react';
import {
    Clock,
    FileQuestion,
    ServerCrash,
    ShieldX,
    Wrench,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageLayout } from '@/components/layout/page-layout';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import { dashboard, login } from '@/routes';
import { edit as editProfile } from '@/routes/profile';

type ErrorStatus = 403 | 404 | 429 | 500 | 503;

const statusIcons: Record<ErrorStatus, LucideIcon> = {
    403: ShieldX,
    404: FileQuestion,
    429: Clock,
    500: ServerCrash,
    503: Wrench,
};

/**
 * The qiick error page (app-ui `docs/error-pages.md`), shown in the app shell for signed-in users
 * and in the auth layout for guests. A throttled data export returns the user to profile settings
 * with the remaining wait rounded up to a whole minute.
 */
export default function ErrorPage({
    status,
    retryAfterSeconds = 0,
}: {
    status: ErrorStatus;
    retryAfterSeconds?: number;
}) {
    const { t } = useTranslation();
    const isSignedIn = Boolean(
        usePage<{ auth?: { user?: unknown } }>().props.auth?.user,
    );
    const StatusIcon = statusIcons[status];
    const title = t(`errors.${status}.title`);
    const isExportThrottled = status === 429;
    const description =
        isExportThrottled && retryAfterSeconds > 0
            ? t('errors.429.retryAfter', {
                  count: Math.ceil(retryAfterSeconds / 60),
              })
            : t(`errors.${status}.description`);
    const shouldRetry = status === 500 || status === 503;

    const returnDestination = isExportThrottled ? editProfile() : dashboard();
    const returnLabel = isExportThrottled
        ? t('errors.429.backToProfile')
        : t('errors.backToDashboard');

    const action = shouldRetry ? (
        <Button type="button" onClick={() => window.location.reload()}>
            {t('errors.tryAgain')}
        </Button>
    ) : (
        <Button asChild>
            <Link href={isSignedIn ? returnDestination : login()}>
                {isSignedIn ? returnLabel : t('errors.signIn')}
            </Link>
        </Button>
    );

    if (!isSignedIn) {
        return (
            <AuthLayout title={title} description={description}>
                <Head title={title} />
                <div data-test="error-page" className="flex justify-center">
                    {action}
                </div>
            </AuthLayout>
        );
    }

    return (
        <AppLayout
            breadcrumbs={[{ title, href: returnDestination }]}
            hasPageHeading
        >
            <Head title={title} />
            <PageLayout>
                <Empty data-test="error-page">
                    <EmptyHeader>
                        <p className="text-sm font-medium text-muted-foreground">
                            {status}
                        </p>
                        <EmptyMedia variant="icon">
                            <StatusIcon />
                        </EmptyMedia>
                        <EmptyTitle>
                            <h1>{title}</h1>
                        </EmptyTitle>
                        <EmptyDescription>{description}</EmptyDescription>
                    </EmptyHeader>
                    <EmptyContent>{action}</EmptyContent>
                </Empty>
            </PageLayout>
        </AppLayout>
    );
}
