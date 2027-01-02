/**
 * Seconds after each background interval starts at which an open page reloads its live data.
 * The scheduled tasks and the projects' pushes run at the start of the interval and take about
 * half a minute, so the data is new and a database that suspends when idle is still awake.
 */
export const RELOAD_OFFSET_SECONDS = 40;

/**
 * Milliseconds from `nowMs` to the next reload: the next start of an interval of
 * `intervalMinutes` (a divisor of 60, counted from the hour) plus the offset.
 */
export function delayUntilNextReload(
    nowMs: number,
    intervalMinutes: number,
): number {
    const intervalMs = Math.max(1, intervalMinutes) * 60_000;
    const offsetMs = RELOAD_OFFSET_SECONDS * 1000;
    const sinceStartMs =
        (((nowMs - offsetMs) % intervalMs) + intervalMs) % intervalMs;

    return intervalMs - sinceStartMs;
}
