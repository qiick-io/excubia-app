import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { delayUntilNextReload } from '@/lib/background-interval';

/**
 * Reloads the given prop right after each background interval starts, instead of on a timer of
 * its own: a poll at any other minute would wake a database that suspends when idle between the
 * scheduled tasks. A hidden tab skips the reload; the next interval catches up.
 */
export function useBackgroundIntervalReload(prop: string): void {
    const { backgroundIntervalMinutes } = usePage().props;

    useEffect(() => {
        let timer: number;
        const schedule = () => {
            timer = window.setTimeout(
                () => {
                    if (!document.hidden) {
                        router.reload({ only: [prop] });
                    }

                    schedule();
                },
                delayUntilNextReload(Date.now(), backgroundIntervalMinutes),
            );
        };

        schedule();

        return () => window.clearTimeout(timer);
    }, [backgroundIntervalMinutes, prop]);
}
