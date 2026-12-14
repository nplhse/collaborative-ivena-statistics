// Tests of the kept DataTable search field (#954). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
    keptSearchFieldAction,
    searchValueFromUrl,
} from '../../../assets/lib/kept-search-field.js';

describe('keptSearchFieldAction', () => {
    it('keeps the field when it already shows the response search', () => {
        assert.equal(
            keptSearchFieldAction({
                fieldValue: 'enc',
                submittedValue: 'enc',
                responseValue: 'enc',
            }),
            'keep',
        );
    });

    it('keeps what the user typed after the last submit, so their pending submit can follow', () => {
        // "enc" was submitted; while the response was on its way the user typed "ounters".
        assert.equal(
            keptSearchFieldAction({
                fieldValue: 'encounters',
                submittedValue: 'enc',
                responseValue: 'enc',
            }),
            'keep',
        );
    });

    it('takes the response search when another navigation changed it', () => {
        // The search badge was removed: the response has no search, the field still shows the submitted one.
        assert.equal(
            keptSearchFieldAction({
                fieldValue: 'encounters',
                submittedValue: 'encounters',
                responseValue: '',
            }),
            'take',
        );
    });
});

describe('searchValueFromUrl', () => {
    it('reads the named parameter of a relative or absolute URL', () => {
        assert.equal(
            searchValueFromUrl('/import?search=ab%20c&page=2', 'search', 'http://localhost/'),
            'ab c',
        );
        assert.equal(
            searchValueFromUrl('http://localhost/import', 'search', 'http://localhost/'),
            '',
        );
    });
});
