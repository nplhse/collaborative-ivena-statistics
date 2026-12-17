// Steps, status and the one next action of the guided tool (#2467). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import '../../../src/Encounter/UI/DataPrep/js/data-prep-core.js';

const prep = globalThis.EncounterDataPrep;

// A loaded key, map and export with a clean result: the state before saving.
const checked = {
    key: true,
    map: 'loaded',
    source: 'loaded',
    check: 'done',
    rows: 6,
    unmapped: 0,
    contentPassed: true,
};

describe('guide', () => {
    it('lists the six steps in the order of the tool', () => {
        assert.deepEqual(prep.GUIDE_STEPS, ['key', 'map', 'source', 'check', 'save', 'upload']);
    });

    it('starts at the key the first time, with the map optional', () => {
        const state = prep.guide({});

        assert.equal(state.active, 'key');
        assert.deepEqual(state.steps, {
            key: 'active',
            map: 'optional',
            source: 'open',
            check: 'open',
            save: 'open',
            upload: 'open',
        });
        assert.deepEqual(state.next, { message: 'key', action: 'loadKey', secondary: null });
        assert.deepEqual(state.missing, { run: 'key', save: 'key' });
    });

    it('starts at the export when key and map were remembered', () => {
        const state = prep.guide({ key: true, map: 'loaded', remembered: true });

        assert.equal(state.active, 'source');
        assert.equal(state.steps.key, 'done');
        assert.equal(state.steps.map, 'done');
        assert.equal(state.steps.source, 'active');
        assert.deepEqual(state.next, {
            message: 'sourceRemembered',
            action: 'loadSource',
            secondary: null,
        });
        assert.deepEqual(state.missing, { run: 'source', save: 'source' });
    });

    it('goes on to the export without a map: the map step stays optional', () => {
        const state = prep.guide({ key: true });

        assert.equal(state.active, 'source');
        assert.equal(state.steps.map, 'optional');
        assert.equal(state.next.message, 'source');
    });

    it('marks the map step as not needed when no profile has local map sections (#2743)', () => {
        assert.equal(prep.guide({ mapNeeded: false }).steps.map, 'notNeeded');
        assert.equal(
            prep.guide({ ...checked, map: 'none', mapNeeded: false }).steps.map,
            'notNeeded',
        );
    });

    it('asks for another export when the format was not recognised', () => {
        const state = prep.guide({ key: true, source: 'error' });

        assert.equal(state.active, 'source');
        assert.equal(state.steps.source, 'warning');
        assert.deepEqual(state.next, {
            message: 'sourceError',
            action: 'loadSource',
            secondary: null,
        });
    });

    it('shows the running check without an action', () => {
        const state = prep.guide({ ...checked, check: 'running' });

        assert.equal(state.active, 'check');
        assert.deepEqual(state.next, { message: 'running', action: null, secondary: null });
        assert.equal(state.missing.save, 'check');
    });

    it('offers the check when an export is loaded but not checked', () => {
        const state = prep.guide({ ...checked, check: 'none' });

        assert.equal(state.next.action, 'run');
        assert.deepEqual(state.missing, { run: null, save: 'check' });
    });

    it('recommends assigning unmapped values and offers saving anyway', () => {
        const state = prep.guide({ ...checked, unmapped: 3 });

        assert.equal(state.active, 'check');
        assert.equal(state.steps.check, 'warning');
        assert.deepEqual(state.next, { message: 'unmapped', action: 'assign', secondary: 'save' });
        assert.equal(state.missing.save, null);
    });

    it('asks to confirm content findings before saving', () => {
        const state = prep.guide({ ...checked, contentPassed: false });

        assert.deepEqual(state.next, {
            message: 'content',
            action: 'acknowledge',
            secondary: null,
        });
        assert.equal(state.missing.save, 'acknowledge');
        assert.equal(
            prep.guide({ ...checked, contentPassed: false, acknowledged: true }).next.action,
            'save',
        );
    });

    it('cannot save an empty result', () => {
        const state = prep.guide({ ...checked, rows: 0 });

        assert.equal(state.next.message, 'noRows');
        assert.equal(state.missing.save, 'rows');
    });

    it('moves on to saving a clean result', () => {
        const state = prep.guide(checked);

        assert.equal(state.active, 'save');
        assert.equal(state.steps.check, 'done');
        assert.deepEqual(state.next, { message: 'save', action: 'save', secondary: null });
    });

    it('asks to save changed mappings first, with the exchange file as the second action', () => {
        const state = prep.guide({ ...checked, map: 'unsaved' });

        assert.equal(state.active, 'save');
        assert.equal(state.steps.map, 'warning');
        assert.deepEqual(state.next, {
            message: 'mapUnsaved',
            action: 'saveMap',
            secondary: 'save',
        });
    });

    it('keeps reminding of unsaved mappings after the exchange file was saved', () => {
        const state = prep.guide({ ...checked, map: 'unsaved', saved: true });

        // Saving is not finished while the mappings are not saved; the upload waits.
        assert.equal(state.active, 'save');
        assert.equal(state.steps.upload, 'open');
        assert.deepEqual(state.next, { message: 'mapUnsaved', action: 'saveMap', secondary: null });
    });

    it('ends at the upload in the application', () => {
        const state = prep.guide({ ...checked, saved: true });

        assert.equal(state.active, 'upload');
        assert.deepEqual(state.steps, {
            key: 'done',
            map: 'done',
            source: 'done',
            check: 'done',
            save: 'done',
            upload: 'active',
        });
        assert.deepEqual(state.next, { message: 'upload', action: 'openUpload', secondary: null });
    });

    it('goes to the upload after saving anyway with unmapped values', () => {
        const state = prep.guide({ ...checked, unmapped: 3, saved: true });

        assert.equal(state.active, 'upload');
        assert.equal(state.steps.check, 'warning');
    });

    it('blocks everything below the minimum version', () => {
        const state = prep.guide({ ...checked, blocked: true });

        assert.equal(state.active, null);
        assert.deepEqual(state.next, { message: 'blocked', action: 'update', secondary: null });
        assert.deepEqual(state.missing, { run: 'blocked', save: 'blocked' });
    });
});
