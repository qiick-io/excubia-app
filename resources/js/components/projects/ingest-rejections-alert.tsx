import { AlertTriangle } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';

export type IngestRejectionRow = {
    endpoint: string;
    status: number;
    reason: string;
    count: number;
};

/**
 * The project's pushes Excubia rejected in the last 24 hours, so lost reports or runtime show
 * on the project page and not only on the System page, and the warning of an accepted report
 * whose schedule repeats a task id with different settings. Nothing when there are none.
 */
export function IngestRejectionsAlert({
    rows,
}: {
    rows: IngestRejectionRow[];
}) {
    const { t } = useTranslation();
    // An accepted push with a warning (status below 400) is told apart from a rejected one.
    const rejected = rows.filter((row) => row.status >= 400);
    const isScheduleAmbiguous = rows.some((row) => row.status < 400);

    if (rows.length === 0) {
        return null;
    }

    return (
        <Alert variant="warning" className="mb-4">
            <AlertTriangle />
            <AlertTitle>
                {rejected.length > 0
                    ? t('report.ingestRejections.title')
                    : t('report.ingestRejections.ambiguousTitle')}
            </AlertTitle>
            <AlertDescription>
                {rejected.length > 0 ? (
                    <>
                        <p>{t('report.ingestRejections.description')}</p>
                        <ul className="list-inside list-disc font-mono text-xs">
                            {rejected.map((row) => (
                                <li
                                    key={`${row.endpoint}-${row.status}-${row.reason}`}
                                >
                                    {t('report.ingestRejections.row', row)}
                                </li>
                            ))}
                        </ul>
                    </>
                ) : null}
                {isScheduleAmbiguous ? (
                    <p>{t('report.ingestRejections.ambiguous')}</p>
                ) : null}
            </AlertDescription>
        </Alert>
    );
}
