import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
    rememberFlashDeliveryId,
    shouldAnnounceFlashToast,
} from '../resources/js/lib/flash-toast-delivery.ts';

describe('shouldAnnounceFlashToast', () => {
    it('announces a new delivery id and skips a replay of the same id', () => {
        const consumed = new Set();

        assert.equal(shouldAnnounceFlashToast('01HX', consumed), true);
        rememberFlashDeliveryId('01HX', consumed);
        assert.equal(shouldAnnounceFlashToast('01HX', consumed), false);
    });

    it('announces independently delivered identical text with distinct ids', () => {
        const consumed = new Set(['01HX']);

        assert.equal(shouldAnnounceFlashToast('01HY', consumed), true);
    });

    it('skips interleaved replays of a spent id after another delivery', () => {
        const consumed = new Set();

        assert.equal(shouldAnnounceFlashToast('A', consumed), true);
        rememberFlashDeliveryId('A', consumed);
        assert.equal(shouldAnnounceFlashToast('B', consumed), true);
        rememberFlashDeliveryId('B', consumed);
        assert.equal(shouldAnnounceFlashToast('A', consumed), false);
    });

    it('always announces legacy payloads without an id', () => {
        const consumed = new Set(['01HX']);

        assert.equal(shouldAnnounceFlashToast(undefined, consumed), true);
        assert.equal(shouldAnnounceFlashToast('', consumed), true);
    });
});
