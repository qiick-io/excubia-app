/**
 * Open pages reload live data only inside the window after each background interval starts
 * (20 to 40 seconds, in server time), so they wake a database that suspends when idle no more
 * often than the scheduled tasks do.
 *
 * The harness drives the reloader the way useBackgroundIntervalReload does: each response carries
 * a new server time and replaces the reloader (the hook's effect runs again), with the skew from
 * createSkewTracker.
 *
 * Lives under scripts/ so `tsc` does not type-check it; Node strips the types of the lib on import.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    createIntervalReloader,
    createSkewTracker,
    delayUntilNextReload,
} from '../resources/js/lib/background-interval.ts';

const at = (time) => Date.parse(`2027-01-02T${time}Z`);
const clockTime = (ms) => new Date(ms).toISOString().slice(11, 19);

/**
 * A page whose browser clock is `skewMs` ahead of the server, opened at server time `openedAt`.
 * With `isAutoResponding` off, a request stays in flight until `respond()`.
 */
function page(openedAt, { skewMs = 0, isAutoResponding = true } = {}) {
    let browserNow = openedAt + skewMs;
    let isHidden = false;
    let timers = [];
    let nextId = 1;
    const requests = [];
    const skewOf = createSkewTracker();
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
    // Requests in flight; a response arrives after the callback returns, as router.reload's does.
    let inFlight = [];
    const load = (serverTime) => {
        reloader?.stop();
        reloader = createIntervalReloader(
            {
                minutes: 15,
                reloadOffsetSeconds: 20,
                reloadWindowSeconds: 20,
                serverTime,
            },
            (onSettled) => {
                const serverNow = browserNow - skewMs;
                requests.push(clockTime(serverNow));
                inFlight.push({ onSettled });
            },
            clock,
            skewOf(serverTime, browserNow),
        );
        reloader.start();
    };
    const respond = () => {
        const responses = inFlight;
        inFlight = [];

        // The server stamps the response when it answers: now.
        for (const response of responses) {
            load(browserNow - skewMs);
            response.onSettled();
        }
    };
    /** The requests in flight end without a response (router.reload's onFinish after an error). */
    const fail = () => {
        const responses = inFlight;
        inFlight = [];

        for (const response of responses) {
            response.onSettled();
        }
    };
    const afterCallback = () => {
        if (isAutoResponding) {
            respond();
        }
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
            afterCallback();
        }
    };

    load(openedAt);

    return {
        requests,
        respond,
        fail,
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
        /** visibilitychange to visible, or pageshow of a page restored from the back-forward cache. */
        show() {
            isHidden = false;
            reloader.onVisible();
            afterCallback();
        },
        /** The tab becomes visible at `serverTime` before its late timer runs, which runs next. */
        showBeforeLateTimer(serverTime) {
            browserNow = serverTime + skewMs;
            this.show();
            runDueTimers();
        },
        /** Back to a page Inertia restores from history, with the server time of its snapshot. */
        back(snapshotServerTime) {
            load(snapshotServerTime);
        },
    };
}

void test('waits for the next interval start plus the offset', () => {
    assert.equal(
        delayUntilNextReload(at('09:07:00'), 15, 20),
        at('09:15:20') - at('09:07:00'),
    );
    assert.equal(delayUntilNextReload(at('09:15:00'), 15, 20), 20_000);
    assert.equal(delayUntilNextReload(at('09:15:20'), 15, 20), 15 * 60_000);
    assert.equal(delayUntilNextReload(at('09:15:10'), 1, 20), 10_000);
});

void test('reloads once per interval, 20 seconds after it starts', () => {
    const tab = page(at('09:07:00'));
    tab.until(at('09:46:00'));

    assert.deepEqual(tab.requests, ['09:15:20', '09:30:20', '09:45:20']);
});

void test('counts in server time when the browser clock is fast or slow', () => {
    for (const skewMs of [60_000, -120_000, 7 * 60_000]) {
        const tab = page(at('09:07:00'), { skewMs });
        tab.until(at('09:31:00'));

        assert.deepEqual(
            tab.requests,
            ['09:15:20', '09:30:20'],
            `skew ${skewMs}`,
        );
    }
});

void test('keeps the measured skew on a page restored by Back', () => {
    const tab = page(at('09:07:00'), { skewMs: 60_000 });
    tab.until(at('09:14:00'));
    // The restored snapshot says 09:07:00; measured now, it would shift the reload to 09:22:20.
    tab.back(at('09:07:00'));
    tab.until(at('09:23:00'));

    assert.deepEqual(tab.requests, ['09:15:20']);
});

void test('a page restored from the back-forward cache reloads once, then stays in the window', () => {
    const tab = page(at('09:07:00'));
    tab.hide();
    tab.suspendUntil(at('09:27:00'));
    tab.show();
    tab.until(at('09:46:00'));

    assert.deepEqual(tab.requests, ['09:27:00', '09:30:20', '09:45:20']);
});

void test('a late timer after the window closes sends nothing and waits for the next window', () => {
    for (const lateUntil of ['09:15:40', '09:16:10', '09:22:00']) {
        const tab = page(at('09:07:00'));
        tab.suspendUntil(at(lateUntil));

        assert.deepEqual(tab.requests, [], `timer late until ${lateUntil}`);

        tab.until(at('09:31:00'));

        assert.deepEqual(tab.requests, ['09:30:20']);
    }
});

void test('a timer throttled to a moment inside the window still reloads', () => {
    const tab = page(at('09:07:00'));
    tab.suspendUntil(at('09:15:35'));

    assert.deepEqual(tab.requests, ['09:15:35']);
});

void test('one reload at a time: the visibility catch-up and a late timer share one request', () => {
    const tab = page(at('09:07:00'), { isAutoResponding: false });
    tab.hide();
    tab.until(at('09:15:19'));
    // Back at 09:15:21: the visibility event runs before the delayed 09:15:20 timer.
    tab.showBeforeLateTimer(at('09:15:21'));
    tab.until(at('09:15:30'));

    assert.deepEqual(tab.requests, ['09:15:21']);

    tab.respond();
    tab.until(at('09:31:00'));

    assert.deepEqual(tab.requests, ['09:15:21', '09:30:20']);
});

void test('a request that fails frees the next window', () => {
    const tab = page(at('09:07:00'), { isAutoResponding: false });
    tab.until(at('09:15:20'));
    tab.fail();
    tab.until(at('09:31:00'));

    assert.deepEqual(tab.requests, ['09:15:20', '09:30:20']);
});

void test('a tab hidden at the reload catches up when it returns inside the window', () => {
    const tab = page(at('09:07:00'));
    tab.hide();
    tab.until(at('09:15:21'));

    assert.deepEqual(tab.requests, []);

    tab.show();

    assert.deepEqual(tab.requests, ['09:15:21']);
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

    assert.deepEqual(tab.requests, ['09:25:00', '09:30:20']);
});

void test('a push that lands after the reload shows at the next one, and no request goes out between', () => {
    const tab = page(at('09:07:00'));
    tab.until(at('09:15:20'));
    // The push commits at 09:15:21; the page keeps showing data "updated at 09:15:20".
    tab.until(at('09:30:19'));

    assert.deepEqual(tab.requests, ['09:15:20']);

    tab.until(at('09:30:20'));

    assert.deepEqual(tab.requests, ['09:15:20', '09:30:20']);
});
