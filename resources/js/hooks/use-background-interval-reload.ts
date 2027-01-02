import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { createIntervalReloader } from '@/lib/background-interval';

const browserClock = {
    now: () => Date.now(),
    setTimeout: (callback: () => void, delayMs: number) =>
        window.setTimeout(callback, delayMs),
    clearTimeout: (timer: number) => window.clearTimeout(timer),
    isHidden: () => document.hidden,
};

/**
 * Reloads the given prop only while the scheduled tasks keep a database that suspends when idle
 * awake (createIntervalReloader), and returns the server time the data on the page is from. The
 * reload also asks for `backgroundInterval`, so each response renews the clock skew and that time.
 */
export function useBackgroundIntervalReload(prop: string): number {
    const { backgroundInterval } = usePage().props;
    const { minutes, reloadOffsetSeconds, reloadWindowSeconds, serverTime } =
        backgroundInterval;

    useEffect(() => {
        const reloader = createIntervalReloader(
            { minutes, reloadOffsetSeconds, reloadWindowSeconds, serverTime },
            () => router.reload({ only: [prop, 'backgroundInterval'] }),
            browserClock,
        );
        const onVisibilityChange = () => {
            if (!document.hidden) {
                reloader.onVisible();
            }
        };

        reloader.start();
        document.addEventListener('visibilitychange', onVisibilityChange);

        return () => {
            reloader.stop();
            document.removeEventListener(
                'visibilitychange',
                onVisibilityChange,
            );
        };
    }, [minutes, reloadOffsetSeconds, reloadWindowSeconds, serverTime, prop]);

    return serverTime;
}
