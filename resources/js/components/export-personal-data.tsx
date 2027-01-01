import { Download } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import PersonalDataExportController from '@/actions/App/Http/Controllers/Settings/PersonalDataExportController';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { downloadConfirmedAttachment } from '@/lib/download-confirmed-attachment';
import { toast } from '@/lib/toast';

/** Settings → Profile: confirms and downloads the signed-in person's personal data as JSON. */
export default function ExportPersonalData() {
    const { t } = useTranslation();
    const [isExporting, setIsExporting] = useState(false);

    async function download() {
        if (isExporting) {
            return;
        }

        setIsExporting(true);
        try {
            await downloadConfirmedAttachment(
                PersonalDataExportController.url(),
                'excubia-personal-data.json',
            );
        } catch (error) {
            if (!(
                error instanceof DOMException && error.name === 'AbortError'
            )) {
                toast.error(t('settings.exportData.failed'));
            }
        } finally {
            setIsExporting(false);
        }
    }

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.exportData.title')}
                description={t('settings.exportData.description')}
            />
            <Button
                type="button"
                variant="outline"
                aria-disabled={isExporting}
                onClick={download}
                data-test="export-personal-data-button"
            >
                <Download aria-hidden="true" />
                {t('settings.exportData.button')}
            </Button>
        </div>
    );
}
