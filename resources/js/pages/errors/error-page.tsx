import { Head, Link, usePage } from '@inertiajs/react';
import { Clock } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { ErrorPage as SharedErrorPage } from '@/components/error-page';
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

/**
 * The qiick error page (app-ui `docs/error-pages.md`), shown in the app shell for signed-in users
 * and in the auth layout for guests. Standard statuses use `@qiick/error-page`. A throttled data
 * export (429) returns the user to profile settings with the remaining wait rounded up to a minute.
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

    if (status === 429) {
        const title = t('errors.429.title');
        const description =
            retryAfterSeconds > 0
                ? t('errors.429.retryAfter', {
                      count: Math.ceil(retryAfterSeconds / 60),
                  })
                : t('errors.429.description');
        const returnDestination = editProfile();
        const action = (
            <Button asChild>
                <Link href={isSignedIn ? returnDestination : login()}>
                    {isSignedIn
                        ? t('errors.429.backToProfile')
                        : t('errors.signIn')}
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
                                <Clock />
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

    const title = t(`errors.${status}.title`);
    const recoveryHref = isSignedIn ? dashboard.url() : login.url();
    const content = (
        <div data-test="error-page">
            <SharedErrorPage
                status={status}
                recoveryHref={recoveryHref}
                isSignedIn={isSignedIn}
            />
        </div>
    );

    if (!isSignedIn) {
        return (
            <AuthLayout
                title={title}
                description={t(`errors.${status}.description`)}
            >
                <Head title={title} />
                {content}
            </AuthLayout>
        );
    }

    return (
        <AppLayout breadcrumbs={[{ title, href: dashboard() }]} hasPageHeading>
            <Head title={title} />
            <PageLayout>{content}</PageLayout>
        </AppLayout>
    );
}
