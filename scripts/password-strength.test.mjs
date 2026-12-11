/**
 * The advisory strength meter follows the password policy: length only, no
 * reward for mixing character classes (NIST SP 800-63B-4).
 *
 * Lives under scripts/ so `tsc` does not type-check it; Node strips the
 * types of the lib on import.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { evaluatePasswordStrength } from '../resources/js/lib/password-strength.ts';

void test('rates by length only', () => {
    assert.equal(evaluatePasswordStrength('').progress, 0);
    assert.equal(evaluatePasswordStrength('Aa1!Aa1!Aa1').level, 'weak');
    assert.equal(evaluatePasswordStrength('aaaaaaaaaaaa').level, 'medium');
    assert.deepEqual(evaluatePasswordStrength('correct horse b'), {
        progress: 100,
        level: 'strong',
    });
});

void test('counts characters, not UTF-16 units', () => {
    assert.equal(evaluatePasswordStrength('😀'.repeat(14)).level, 'medium');
});
