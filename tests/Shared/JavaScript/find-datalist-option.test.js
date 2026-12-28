import assert from 'node:assert/strict';
import { test } from 'node:test';
import { findDatalistOption } from '../../../assets/lib/find-datalist-option.js';

const options = [{ value: 'Sepsis' }, { value: 'Sepsis (child)' }, { value: 'Stroke (421)' }];

test('an exact text selects its option although others start with it', () => {
    assert.equal(findDatalistOption(options, ' sepsis ', true), options[0]);
});

test('a beginning selects the only option that starts with it', () => {
    assert.equal(findDatalistOption(options, 'str', true), options[2]);
    assert.equal(findDatalistOption(options, 'str', false), null);
});

test('a beginning that several options share selects nothing', () => {
    assert.equal(findDatalistOption(options, 'S', true), null);
});

test('an empty text selects nothing', () => {
    assert.equal(findDatalistOption([{ value: 'Sepsis' }], ' ', true), null);
});
