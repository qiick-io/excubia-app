/**
 * Open pages reload live data just after each background interval starts, so they wake a
 * database that suspends when idle no more often than the scheduled tasks do.
 *
 * Lives under scripts/ so `tsc` does not type-check it; Node strips the types of the lib on import.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { delayUntilNextReload } from '../resources/js/lib/background-interval.ts';

const at = (time) => Date.parse(`2027-01-02T${time}Z`);

void test('waits for the next interval start plus the offset', () => {
    assert.equal(
        delayUntilNextReload(at('09:07:00'), 15),
        at('09:15:40') - at('09:07:00'),
    );
    assert.equal(delayUntilNextReload(at('09:15:00'), 15), 40_000);
    assert.equal(
        delayUntilNextReload(at('09:15:50'), 15),
        at('09:30:40') - at('09:15:50'),
    );
});

void test('never reloads twice in one interval', () => {
    assert.equal(delayUntilNextReload(at('09:15:40'), 15), 15 * 60_000);
});

void test('follows a configured interval of one minute', () => {
    assert.equal(delayUntilNextReload(at('09:15:20'), 1), 20_000);
});
