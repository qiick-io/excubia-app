import { useTranslation } from 'react-i18next';

export type RejectionProject = {
    name: string;
    slug: string;
    /** Rejected pushes (4xx) in the last 24 hours. */
    count: number;
    /** Accepted pushes with a warning, such as ambiguous schedule task ids. */
    warnings: number;
};

/**
 * The projects behind the System page's ingest rejections, with their rejected pushes and the
 * warning about ambiguous schedule task ids. Nothing when there are none.
 */
export function RejectionProjects({
    projects,
}: {
    projects: RejectionProject[];
}) {
    const { t } = useTranslation();

    if (projects.length === 0) {
        return null;
    }

    return (
        <ul className="mt-3 space-y-1 text-sm">
            {projects.map((project) => (
                <li key={project.slug}>
                    {[
                        project.count > 0
                            ? t('system.rejections.project', {
                                  project: project.name,
                                  count: project.count,
                              })
                            : null,
                        project.warnings > 0
                            ? t('system.rejections.ambiguousSchedule', {
                                  project: project.name,
                              })
                            : null,
                    ]
                        .filter(Boolean)
                        .join(' ')}
                </li>
            ))}
        </ul>
    );
}
