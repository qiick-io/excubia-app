import { Link } from '@inertiajs/react';
import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import projectsRoutes from '@/routes/projects';
import { useDateFormat } from '@/lib/date-format';

export type ProjectRef = { slug: string; name: string };

/** A dismissal of the finding lifecycle (#18): `until` is the last day, null for good. */
export type Dismissal = { reason: string | null; until: string | null };

export function dismissalText(
    t: TFunction,
    day: (day: string) => string,
    dismissal: Dismissal,
): string {
    const status =
        dismissal.until !== null
            ? t('findings.dismissedUntil', { date: day(dismissal.until) })
            : t('findings.dismissedForGood');

    return dismissal.reason !== null
        ? `${status}: ${dismissal.reason}`
        : status;
}

export function DismissalText({ dismissal }: { dismissal: Dismissal }) {
    const { t } = useTranslation();
    const dates = useDateFormat();

    return <>{dismissalText(t, dates.day, dismissal)}</>;
}

export function ProjectLink({ project }: { project: ProjectRef }) {
    return (
        <Link
            href={projectsRoutes.show.url(project.slug)}
            className="font-medium underline-offset-4 hover:underline"
        >
            {project.name}
        </Link>
    );
}
