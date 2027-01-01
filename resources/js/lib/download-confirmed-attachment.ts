import { identityFetch } from '@/lib/identity-confirmation';

/** Downloads the file returned by an exact, confirmed export request. */
export async function downloadConfirmedAttachment(
    url: string,
    fallbackFilename: string,
): Promise<void> {
    const response = await identityFetch(url, {
        headers: { Accept: 'application/json' },
    });
    const attachment = response.headers.get('Content-Disposition');
    if (!response.ok || !attachment) {
        throw new Error('Export unavailable');
    }

    const fileUrl = URL.createObjectURL(await response.blob());
    const link = document.createElement('a');
    link.href = fileUrl;
    link.download =
        attachment.match(/filename="?([a-z0-9-]+\.(?:csv|json))"?/i)?.[1] ??
        fallbackFilename;
    link.click();
    window.setTimeout(() => URL.revokeObjectURL(fileUrl), 0);
}
