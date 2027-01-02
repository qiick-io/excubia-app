/**
 * Open pages reload live data only inside the window after each background interval starts, so
 * they wake a database that suspends when idle no more often than the scheduled tasks do.
 *
 * The harness drives the reloader the way useBackgroundIntervalReload does: each reload answers
 * with a new server time, which replaces the reloader (the hook's effect runs again).
 *
 * Lives under scripts/ so `tsc` does not type-check it; Node strips the types of the lib on import.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    createIntervalReloader,
    delayUntilNextReload,
} from '../resources/js/lib/background-interval.ts';

const at = (time) => Date.parse(`2027-01-02T${time}Z`);
const clockTime = (ms) => new Date(ms).toISOString().slice(11, 19);

/** A page whose browser clock is `skewMs` ahead of the server, opened at server time `openedAt`. */
function page(openedAt, { skewMs = 0 } = {}) {
    let browserNow = openedAt + skewMs;
    let isHidden = false;
    let timers = [];
    let nextId = 1;
    const requests = [];
    const clock = {
        now: () => browserNow,
        setTimeout: (callback, delayMs) => {
            timers.push({ id: nextId, due: browserNow + delayMs, callback });

            return nextId++;
        },
        clearTimeout: (id) => {
            timers = timers.filter((timer) => timer.id !== id);
        },
        isHidden: () => isHidden,
    };
    let reloader;
    // The response arrives after the callback returns, as router.reload's does.
    let pendingResponse = null;
    const respond = () => {
        if (pendingResponse !== null) {
            const serverTime = pendingResponse;
            pendingResponse = null;
            load(serverTime);
        }
    };
    const load = (serverTime) => {
        reloader?.stop();
        reloader = createIntervalReloader(
            {
                minutes: 15,
                reloadOffsetSeconds: 40,
                reloadWindowSeconds: 40,
                serverTime,
            },
            () => {
                const serverNow = browserNow - skewMs;
                requests.push(clockTime(serverNow));
                pendingResponse = serverNow;
            },
            clock,
        );
        reloader.start();
    };
    const runDueTimers = () => {
        for (;;) {
            const due = timers
                .filter((timer) => timer.due <= browserNow)
                .sort((first, second) => first.due - second.due)[0];

            if (due === undefined) {
                return;
            }

            timers = timers.filter((timer) => timer !== due);
            due.callback();
            respond();
        }
    };

    load(openedAt);

    return {
        requests,
        /** Lets server time pass with timers firing on time. */
        until(serverTime) {
            for (;;) {
                const next = timers
                    .map((timer) => timer.due)
                    .filter((due) => due <= serverTime + skewMs)
                    .sort((first, second) => first - second)[0];

                if (next === undefined) {
                    break;
                }

                browserNow = next;
                runDueTimers();
            }

            browserNow = serverTime + skewMs;
        },
        /** Lets server time pass with no timer firing (a suspended tab), then fires the late ones. */
        suspendUntil(serverTime) {
            browserNow = serverTime + skewMs;
            runDueTimers();
        },
        hide() {
            isHidden = true;
        },
        show() {
            isHidden = false;
            reloader.onVisible();
            respond();
        },
    };
}

void test('waits for the next interval start plus the offset', () => {
    assert.equal(
        delayUntilNextReload(at('09:07:00'), 15, 40),
        at('09:15:40') - at('09:07:00'),
    );
    assert.equal(delayUntilNextReload(at('09:15:00'), 15, 40), 40_000);
    assert.equal(delayUntilNextReload(at('09:15:40'), 15, 40), 15 * 60_000);
    assert.equal(delayUntilNextReload(at('09:15:20'), 1, 40), 20_000);
});

void test('reloads once per interval, 40 seconds after it starts', () => {
    const tab = page(at('09:07:00'));
    tab.until(at('09:46:00'));

    assert.deepEqual(tab.requests, ['09:15:40', '09:30:40', '09:45:40']);
});

void test('counts in server time when the browser clock is fast or slow', () => {
    for (const skewMs of [60_000, -120_000, 7 * 60_000]) {
        const tab = page(at('09:07:00'), { skewMs });
        tab.until(at('09:31:00'));

        assert.deepEqual(
            tab.requests,
            ['09:15:40', '09:30:40'],
            `skew ${skewMs}`,
        );
    }
});

void test('a delayed timer outside the window sends nothing and re-arms for the next one', () => {
    const tab = page(at('09:07:00'));
    tab.suspendUntil(at('09:22:00'));

    assert.deepEqual(tab.requests, []);

    tab.until(at('09:31:00'));

    assert.deepEqual(tab.requests, ['09:30:40']);
});

void test('a timer throttled into the window still reloads', () => {
    const tab = page(at('09:07:00'));
    tab.suspendUntil(at('09:16:10'));

    assert.deepEqual(tab.requests, ['09:16:10']);
});

void test('a tab hidden at the reload catches up when it returns inside the window', () => {
    const tab = page(at('09:07:00'));
    tab.hide();
    tab.until(at('09:15:41'));

    assert.deepEqual(tab.requests, []);

    tab.show();

    assert.deepEqual(tab.requests, ['09:15:41']);
});

void test('a returning tab outside the window reloads only when its data is older than an interval', () => {
    const tab = page(at('09:07:00'));
    tab.hide();
    tab.until(at('09:20:00'));
    tab.show();

    assert.deepEqual(tab.requests, [], 'data from 09:07 is 13 minutes old');

    tab.hide();
    tab.until(at('09:25:00'));
    tab.show();

    assert.deepEqual(tab.requests, ['09:25:00']);

    tab.until(at('09:31:00'));

    assert.deepEqual(tab.requests, ['09:25:00', '09:30:40']);
});

void test('a push that lands after the reload shows at the next one, and no request goes out between', () => {
    const tab = page(at('09:07:00'));
    tab.until(at('09:15:40'));
    // The push commits at 09:15:41; the page keeps showing data "updated at 09:15:40".
    tab.until(at('09:30:39'));

    assert.deepEqual(tab.requests, ['09:15:40']);

    tab.until(at('09:30:40'));

    assert.deepEqual(tab.requests, ['09:15:40', '09:30:40']);
});
