/**
 * First Inertia validation message for destructive dialogs (#761).
 *
 * Lives under scripts/ so `tsc` does not type-check it; Node strips the
 * types of the lib on import.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { firstInertiaError } from '../resources/js/lib/first-inertia-error.ts';

void test('returns the first non-empty string error', () => {
    assert.equal(
        firstInertiaError(
            { confirmation: 'The typed name does not match.' },
            'fallback',
        ),
        'The typed name does not match.',
    );
});

void test('returns the fallback when the bag has no messages', () => {
    assert.equal(firstInertiaError({}, 'fallback'), 'fallback');
    assert.equal(
        firstInertiaError({ confirmation: undefined }, 'fallback'),
        'fallback',
    );
});
