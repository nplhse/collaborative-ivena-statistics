import test, { describe } from 'node:test';
import assert from 'node:assert/strict';
import {
    repositoryChanges,
    repositorySummary,
} from '../../../assets/page-editor/repository-info.js';

const LABELS = {
    topics: 'Topics',
    release: 'Release',
    license: 'License',
    fetchedAt: 'As of',
    none: 'none',
};

describe('repository info of a plugin', () => {
    test('keeps the texts of the editor and replaces the values of GitHub', () => {
        const changes = repositoryChanges(
            { title: 'ED Visits', text: ' ', package: '' },
            {
                title: 'cois-ed-visit',
                text: 'From GitHub',
                package: '',
                topics: 'ivena',
                license: 'MIT',
                release: '',
                releasedAt: '',
                fetchedAt: '2027-01-02',
            },
        );

        assert.deepEqual(changes, {
            text: 'From GitHub',
            topics: 'ivena',
            license: 'MIT',
            release: '',
            releasedAt: '',
            fetchedAt: '2027-01-02',
        });
    });

    test('names a missing release and leaves out missing topics and license', () => {
        assert.equal(
            repositorySummary(
                { topics: '', license: '', release: '', releasedAt: '', fetchedAt: '2027-01-02' },
                LABELS,
                (date) => date,
            ),
            'Release: none · As of: 2027-01-02',
        );
        assert.equal(
            repositorySummary(
                {
                    topics: 'a, b',
                    license: 'MIT',
                    release: 'v1.0.0',
                    releasedAt: '2026-12-31',
                    fetchedAt: '2027-01-02',
                },
                LABELS,
                (date) => date,
            ),
            'Topics: a, b · Release: v1.0.0 (2026-12-31) · License: MIT · As of: 2027-01-02',
        );
        assert.equal(
            repositorySummary({ fetchedAt: '' }, LABELS, (date) => date),
            '',
        );
    });
});
