import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import {
    rememberFlashDeliveryId,
    shouldAnnounceFlashToast,
} from '@/lib/flash-toast-delivery';
import { toast } from '@/lib/toast';
import type { FlashToast } from '@/types';

/**
 * Surfaces the server's `Inertia::flash('toast', ...)` as a toast after Inertia visits.
 *
 * Dedupes by flash delivery identity (`id`) for the lifetime of the app module so a
 * remount or interleaved replay cannot re-announce a spent delivery, while
 * independently delivered identical text still announces (notifications.md FB1).
 * Legacy payloads without `id` always announce.
 */
export function FlashToasts() {
    useEffect(() => {
        return router.on('flash', (event) => {
            const data = (event as CustomEvent).detail?.flash?.toast as
                | FlashToast
                | undefined;

            if (!data) {
                return;
            }

            if (!shouldAnnounceFlashToast(data.id)) {
                return;
            }

            rememberFlashDeliveryId(data.id);
            toast[data.type](data.message);
        });
    }, []);

    return null;
}
