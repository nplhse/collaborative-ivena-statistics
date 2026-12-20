// Contract between the data preparation tool and the encounter import for `ed_visit` (#1052, #2731). Run with
// `npm run test:js`.
//
// Runs the tool core on the synthetic ORBIS-like sample and keeps the canonical exchange file it writes
// in `fixtures/orbis-mts-sample.ed_visit.csv`. The PHP test `DataPrepToolOutputImportTest` uploads that
// file through the import and expects no file or row rejects. Never edit the fixture by hand: when the
// tool output changes, this test writes the new file and fails once; review and commit it.
//
// The second test pins the bytes of that file apart from the tool version in the manifest (#2467): a change
// to the page or the guide must not change the exchange file. Change the hash only together with a
// deliberate change of the output, and say so in the changelog.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';
import { describe, it } from 'node:test';

import '../../../../../src/Encounter/UI/DataPrep/js/data-prep-core.js';
import '../../../data-prep/js/ed-visit.js';

const prep = globalThis.EncounterDataPrep;
// The ed_visit contribution's files (step 4h of #1300).
const base = new URL('../../../data-prep/', import.meta.url);
const fixtures = new URL('./fixtures/', import.meta.url);
const json = (url) => JSON.parse(readFileSync(url, 'utf8'));

const profile = json(new URL('profiles/orbis-mts.json', base));
const bundledCatalog = json(
    new URL('../../../src/Application/Catalog/mts-de.json', import.meta.url),
);
// The bundled copy in the tool's catalog format, as DataPrepToolRenderer passes it (MtsCatalog::bundledToolCatalog()).
const toolCatalog = (data, aliases = { diagrams: {}, indicators: {} }) =>
    prep.parseCatalog({
        format: 'encounter-mts-catalog',
        version: 1,
        id: data.id,
        diagrams: data.diagrams.map((label) => ({ code: prep.catalogCode(label), name: label })),
        indicators: data.indicators.map((label) => ({
            code: prep.catalogCode(label),
            name: label,
        })),
        aliases,
    });
const catalogs = { 'mts-de': toolCatalog(bundledCatalog) };
const vectors = json(new URL('fingerprint-vectors.json', fixtures));
// The schema as the renderer passes it: the file plus the key rules of the dimension (#1301), which the vectors
// carry (DataPrepContractTest pins them to EdVisitDimension::keyRules(1)).
const schema = { ...json(new URL('schema/ed_visit.v1.json', base)), keys: vectors.keys };
const output = new URL('orbis-mts-sample.ed_visit.csv', fixtures);

// The released tool version (`app.encounter.data_prep.version`), as the tool writes it into the manifest.
const toolVersion = readFileSync(
    new URL('../../../../../config/packages/app.yaml', import.meta.url),
    'utf8',
).match(/data_prep:\s*\n\s*version:\s*'(\d+\.\d+\.\d+)'/)[1];

describe('exchange file for the import contract test', () => {
    it('is the current output of the tool for the synthetic sample', async () => {
        const { text } = prep.decodeBytes(readFileSync(new URL('orbis-mts-sample.csv', fixtures)));
        const result = await prep.transform(prep.readTable(text, profile.source.delimiter), {
            profile,
            schema,
            key: await prep.loadKey({
                format: 'encounter-key',
                version: 1,
                label: 'Test',
                created: '2026-11-12',
                key: vectors.key,
                check: vectors.keyCheck,
            }),
            localMap: prep.loadLocalMap(
                readFileSync(new URL('local-map.sample.json', fixtures), 'utf8'),
                profile,
            ),
            catalogs,
        });
        const file = prep.buildExchangeFile(result, {
            profile,
            schema,
            toolVersion,
            keyCheck: vectors.keyCheck,
        });

        let committed = null;
        try {
            committed = readFileSync(output, 'utf8');
        } catch {
            // first run: no fixture yet
        }
        if (committed !== file) {
            writeFileSync(output, file);
        }
        assert.equal(
            committed,
            file,
            'The tool output changed: fixtures/orbis-mts-sample.ed_visit.csv was regenerated; review and commit it.',
        );
    });

    it('stays byte-identical apart from the tool version in the manifest', () => {
        const withoutVersion = readFileSync(output, 'utf8').replace(/;tool=[^;]*;/, ';tool=;');

        assert.equal(
            createHash('sha256').update(withoutVersion, 'utf8').digest('hex'),
            // Output of tool 1.5.0 (#1981) and of the guided tool (#2467), column `gender` instead of `sex` (#2934).
            'cc91e449a440fd29e8d2d47933019451d615d286ad5ae846aebf46ac1797567e',
        );
    });
});
