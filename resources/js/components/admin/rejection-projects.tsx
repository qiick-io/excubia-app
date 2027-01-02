import { useTranslation } from 'react-i18next';

export type RejectionProject = {
    name: string;
    slug: string;
    count: number;
};

/**
 * Below the System page's ingest rejections: the projects whose accepted token sent rejected
 * pushes, then, apart, the projects whose applied schedule has ambiguous task ids (accepted
 * reports, a warning). Nothing when there are none.
 */
export function RejectionProjects({
    projects,
    ambiguousSchedules,
}: {
    projects: RejectionProject[];
    ambiguousSchedules: RejectionProject[];
}) {
    const { t } = useTranslation();

    if (projects.length === 0 && ambiguousSchedules.length === 0) {
        return null;
    }

    return (
        <ul className="mt-3 space-y-1 text-sm">
            {projects.map((project) => (
                <li key={`rejected-${project.slug}`}>
                    {t('system.rejections.project', {
                        project: project.name,
                        count: project.count,
                    })}
                </li>
            ))}
            {ambiguousSchedules.map((project) => (
                <li key={`ambiguous-${project.slug}`}>
                    {t('system.rejections.ambiguousSchedule', {
                        project: project.name,
                        count: project.count,
                    })}
                </li>
            ))}
        </ul>
    );
}
