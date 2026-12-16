import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { shouldAnnounceFlashToast } from '../resources/js/lib/flash-toast-delivery.ts';

describe('shouldAnnounceFlashToast', () => {
    it('announces a new delivery id and skips a replay of the same id', () => {
        assert.equal(shouldAnnounceFlashToast('01HX', ''), true);
        assert.equal(shouldAnnounceFlashToast('01HX', '01HX'), false);
    });

    it('announces independently delivered identical text with distinct ids', () => {
        assert.equal(shouldAnnounceFlashToast('01HY', '01HX'), true);
    });

    it('always announces legacy payloads without an id', () => {
        assert.equal(shouldAnnounceFlashToast(undefined, '01HX'), true);
        assert.equal(shouldAnnounceFlashToast('', '01HX'), true);
    });
});
