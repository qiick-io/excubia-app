import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { firstInertiaError } from '../resources/js/lib/first-inertia-error.ts';

describe('firstInertiaError', () => {
    it('returns the first non-empty string error', () => {
        assert.equal(
            firstInertiaError(
                { confirmation: 'The typed name does not match.' },
                'fallback',
            ),
            'The typed name does not match.',
        );
    });

    it('returns the fallback when the bag has no messages', () => {
        assert.equal(firstInertiaError({}, 'fallback'), 'fallback');
        assert.equal(
            firstInertiaError({ confirmation: undefined }, 'fallback'),
            'fallback',
        );
    });
});
