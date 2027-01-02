import { useTranslation } from 'react-i18next';

/** The System page's projects whose pushes carried unknown runtime types (#111), most first. */
export function SkippedRuntimeProjects({
    projects,
}: {
    projects: { name: string; slug: string; count: number }[];
}) {
    const { t } = useTranslation();

    if (projects.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                {t('system.skippedRuntime.empty')}
            </p>
        );
    }

    return (
        <ul className="space-y-1 text-sm">
            {projects.map((project) => (
                <li key={project.slug}>
                    {t('system.skippedRuntime.row', {
                        project: project.name,
                        count: project.count,
                    })}
                </li>
            ))}
        </ul>
    );
}
