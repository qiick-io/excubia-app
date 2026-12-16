import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
    activateLinkedTabOnSpace,
    connectedAppsTabFromUrl,
} from '../resources/js/lib/connected-apps-tab.ts';

describe('connectedAppsTabFromUrl', () => {
    it('selects admin only for the exact tab query value', () => {
        assert.equal(
            connectedAppsTabFromUrl('/settings/connected-apps'),
            'personal',
        );
        assert.equal(
            connectedAppsTabFromUrl('/settings/connected-apps?tab=admin'),
            'admin',
        );
        assert.equal(
            connectedAppsTabFromUrl('/settings/connected-apps?tab=admin-old'),
            'personal',
        );
        assert.equal(
            connectedAppsTabFromUrl(
                '/settings/connected-apps?tab=admin#panel',
            ),
            'admin',
        );
    });
});

describe('activateLinkedTabOnSpace', () => {
    it('clicks the focused link on Space', () => {
        let clickCount = 0;
        let preventDefaultCount = 0;

        activateLinkedTabOnSpace({
            key: ' ',
            preventDefault() {
                preventDefaultCount += 1;
            },
            currentTarget: {
                click() {
                    clickCount += 1;
                },
            },
        });

        assert.equal(preventDefaultCount, 1);
        assert.equal(clickCount, 1);
    });
});
