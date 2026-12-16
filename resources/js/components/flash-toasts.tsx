import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { shouldAnnounceFlashToast } from '@/lib/flash-toast-delivery';
import { toast } from '@/lib/toast';
import type { FlashToast } from '@/types';

/**
 * Surfaces the server's `Inertia::flash('toast', ...)` as a toast after Inertia visits.
 *
 * Dedupes by flash delivery identity (`id`) so a remount or history restore cannot
 * replay a spent delivery, while independently delivered identical text still
 * announces (notifications.md FB1). Legacy payloads without `id` always announce.
 */
export function FlashToasts() {
    const lastDeliveryId = useRef('');

    useEffect(() => {
        return router.on('flash', (event) => {
            const data = (event as CustomEvent).detail?.flash?.toast as
                | FlashToast
                | undefined;

            if (!data) {
                return;
            }

            if (!shouldAnnounceFlashToast(data.id, lastDeliveryId.current)) {
                return;
            }

            if (typeof data.id === 'string' && data.id !== '') {
                lastDeliveryId.current = data.id;
            }

            toast[data.type](data.message);
        });
    }, []);

    return null;
}
