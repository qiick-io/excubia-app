/** The shared `backgroundInterval` prop: when the scheduled tasks keep the database awake. */
export type BackgroundIntervalData = {
    minutes: number;
    reloadOffsetSeconds: number;
    reloadWindowSeconds: number;
    /** Server time of the response, in epoch milliseconds: the time the data on the page is from. */
    serverTime: number;
};

/** The browser APIs the reloader uses, injectable so tests can drive time. */
export type ReloadClockContract = {
    now: () => number;
    setTimeout: (callback: () => void, delayMs: number) => number;
    clearTimeout: (timer: number) => void;
    isHidden: () => boolean;
};

export type IntervalReloader = {
    start: () => void;
    stop: () => void;
    /** The tab became visible again. */
    onVisible: () => void;
};

const positive = (value: number, modulus: number): number =>
    ((value % modulus) + modulus) % modulus;

/**
 * Milliseconds from `nowMs` to the next reload: the next start of an interval of
 * `intervalMinutes` (a divisor of 60, counted from the hour) plus `offsetSeconds`.
 */
export function delayUntilNextReload(
    nowMs: number,
    intervalMinutes: number,
    offsetSeconds: number,
): number {
    const intervalMs = Math.max(1, intervalMinutes) * 60_000;

    return intervalMs - positive(nowMs - offsetSeconds * 1000, intervalMs);
}

/**
 * Reloads live data only inside the window after each interval starts, when the scheduled tasks
 * keep a database that suspends when idle awake. Time is server time: the browser clock plus the
 * skew measured from the response. A timer that fires late (a throttled or suspended tab) outside
 * the window sends nothing and waits for the next one. A tab that comes back with data older than
 * an interval reloads at once; inside the window, with data from before it, too.
 */
export function createIntervalReloader(
    interval: BackgroundIntervalData,
    reload: () => void,
    clock: ReloadClockContract,
): IntervalReloader {
    const intervalMs = Math.max(1, interval.minutes) * 60_000;
    const offsetMs = interval.reloadOffsetSeconds * 1000;
    const windowMs = interval.reloadWindowSeconds * 1000;
    const skewMs = interval.serverTime - clock.now();
    const serverNow = () => clock.now() + skewMs;
    /** Milliseconds since the current window opened, or null outside the window. */
    const sinceWindowOpened = (time: number): number | null => {
        const since = positive(time - offsetMs, intervalMs);

        return since < windowMs ? since : null;
    };
    let timer: number | null = null;

    const arm = () => {
        timer = clock.setTimeout(
            fire,
            delayUntilNextReload(
                serverNow(),
                interval.minutes,
                interval.reloadOffsetSeconds,
            ),
        );
    };
    const fire = () => {
        if (!clock.isHidden() && sinceWindowOpened(serverNow()) !== null) {
            reload();
        }

        arm();
    };

    return {
        start: arm,
        stop: () => {
            if (timer !== null) {
                clock.clearTimeout(timer);
            }
        },
        onVisible: () => {
            const now = serverNow();
            const since = sinceWindowOpened(now);
            const isOlderThanInterval = now - interval.serverTime >= intervalMs;
            const isFromBeforeWindow =
                since !== null && interval.serverTime < now - since;

            if (isOlderThanInterval || isFromBeforeWindow) {
                reload();
            }
        },
    };
}
