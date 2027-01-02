import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import {
    createIntervalReloader,
    createSkewTracker,
} from '@/lib/background-interval';

const browserClock = {
    now: () => Date.now(),
    setTimeout: (callback: () => void, delayMs: number) =>
        window.setTimeout(callback, delayMs),
    clearTimeout: (timer: number) => window.clearTimeout(timer),
    isHidden: () => document.hidden,
};
const skewOf = createSkewTracker();

/**
 * Reloads the given prop only while the scheduled tasks keep a database that suspends when idle
 * awake (createIntervalReloader), and returns the server time the data on the page is from. The
 * reload also asks for `backgroundInterval`, so each response renews the clock skew and that time;
 * a page restored from history keeps the skew of the newest response (createSkewTracker).
 */
export function useBackgroundIntervalReload(prop: string): number {
    const { backgroundInterval } = usePage().props;
    const { minutes, reloadOffsetSeconds, reloadWindowSeconds, serverTime } =
        backgroundInterval;

    useEffect(() => {
        const reloader = createIntervalReloader(
            { minutes, reloadOffsetSeconds, reloadWindowSeconds, serverTime },
            (onSettled) =>
                router.reload({
                    only: [prop, 'backgroundInterval'],
                    onFinish: onSettled,
                }),
            browserClock,
            skewOf(serverTime, Date.now()),
        );
        const onVisibilityChange = () => {
            if (!document.hidden) {
                reloader.onVisible();
            }
        };
        // A page restored from the back-forward cache resumes with its old data and timers.
        const onPageShow = (event: PageTransitionEvent) => {
            if (event.persisted) {
                reloader.onVisible();
            }
        };

        reloader.start();
        document.addEventListener('visibilitychange', onVisibilityChange);
        window.addEventListener('pageshow', onPageShow);

        return () => {
            reloader.stop();
            document.removeEventListener(
                'visibilitychange',
                onVisibilityChange,
            );
            window.removeEventListener('pageshow', onPageShow);
        };
    }, [minutes, reloadOffsetSeconds, reloadWindowSeconds, serverTime, prop]);

    return serverTime;
}
