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
 * on the project page and not only on the System page, and the warning while the applied
 * schedule repeats a task id with different settings. Nothing when there are none.
 */
export function IngestRejectionsAlert({
    rows,
    ambiguousTaskIds,
}: {
    rows: IngestRejectionRow[];
    /** Task ids of the applied schedule left out as ambiguous. */
    ambiguousTaskIds: number;
}) {
    const { t } = useTranslation();

    if (rows.length === 0 && ambiguousTaskIds === 0) {
        return null;
    }

    return (
        <Alert variant="warning" className="mb-4">
            <AlertTriangle />
            <AlertTitle>
                {rows.length > 0
                    ? t('report.ingestRejections.title')
                    : t('report.ingestRejections.ambiguousTitle')}
            </AlertTitle>
            <AlertDescription>
                {rows.length > 0 ? (
                    <>
                        <p>{t('report.ingestRejections.description')}</p>
                        <ul className="list-inside list-disc font-mono text-xs">
                            {rows.map((row) => (
                                <li
                                    key={`${row.endpoint}-${row.status}-${row.reason}`}
                                >
                                    {t('report.ingestRejections.row', row)}
                                </li>
                            ))}
                        </ul>
                    </>
                ) : null}
                {ambiguousTaskIds > 0 ? (
                    <p>
                        {t('report.ingestRejections.ambiguous', {
                            count: ambiguousTaskIds,
                        })}
                    </p>
                ) : null}
            </AlertDescription>
        </Alert>
    );
}
