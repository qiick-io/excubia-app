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
 * on the project page and not only on the System page. Nothing when there are none.
 */
export function IngestRejectionsAlert({
    rows,
}: {
    rows: IngestRejectionRow[];
}) {
    const { t } = useTranslation();

    if (rows.length === 0) {
        return null;
    }

    return (
        <Alert variant="warning" className="mb-4">
            <AlertTriangle />
            <AlertTitle>{t('report.ingestRejections.title')}</AlertTitle>
            <AlertDescription>
                <p>{t('report.ingestRejections.description')}</p>
                <ul className="list-inside list-disc font-mono text-xs">
                    {rows.map((row) => (
                        <li key={`${row.endpoint}-${row.status}-${row.reason}`}>
                            {t('report.ingestRejections.row', row)}
                        </li>
                    ))}
                </ul>
            </AlertDescription>
        </Alert>
    );
}
