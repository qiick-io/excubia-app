/**
 * Localized KPI delta labels (#493): the registry kpi-tile formats changes as
 * "+12.5%", so Excubia rewrites the label in the selected UI language.
 *
 * Lives under scripts/ so `tsc` does not type-check it; Node strips the
 * types of the lib on import.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { localizeKpiDelta } from '../resources/js/lib/kpi-delta.ts';

const german = (value, options) => value.toLocaleString('de-DE', options);
const english = (value, options) => value.toLocaleString('en-US', options);
const up = { label: '+5.0%', direction: 'up', tone: 'good' };

void test('keeps a missing delta or previous period', () => {
    assert.equal(localizeKpiDelta(null, 5, 4, german), null);
    assert.equal(localizeKpiDelta(up, 5, null, german), up);
});

void test('formats the percentage in the UI language and keeps direction and tone', () => {
    assert.deepEqual(localizeKpiDelta(up, 105, 100, german), {
        label: '+5,0 %',
        direction: 'up',
        tone: 'good',
    });
    assert.equal(localizeKpiDelta(up, 150, 100, english).label, '+50%');
    assert.equal(localizeKpiDelta(up, 50, 100, english).label, '-50%');
});

void test('uses the absolute change when the previous value is zero', () => {
    assert.equal(localizeKpiDelta(up, 1500, 0, german).label, '+1.500');
    assert.equal(
        localizeKpiDelta({ ...up, direction: 'flat' }, 0, 0, german).label,
        '0',
    );
});
