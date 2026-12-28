// Tests of the data preparation tool core (#1051). Run with `npm run test:js`.
// The core runs with the schema modules of the test bundle (#2731): `test_visit` with a module, `inpatient_stay`
// without one. The ed_visit contribution has its own tests in the ED visit plugin. The sample files are synthetic
// (invented values); never use real exports here.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';

import '../../../src/Encounter/UI/DataPrep/js/data-prep-core.js';
import '../../Fixtures/Plugin/InpatientStay/data-prep/js/test-visit.js';

const prep = globalThis.EncounterDataPrep;
// The test bundle's contribution files (TestVisitDataPrepContribution).
const bundle = new URL('../../Fixtures/Plugin/InpatientStay/', import.meta.url);
const fixtures = new URL('./fixtures/', import.meta.url);
const json = (url) => JSON.parse(readFileSync(url, 'utf8'));

const profile = json(new URL('data-prep/profiles/test-visit-poc.json', bundle));
const vectors = json(new URL('fingerprint-vectors.json', fixtures));
// The schema as the renderer passes it: the file plus the key rules of the dimension (#1301), which the vectors
// carry (DataPrepContractTest pins them to TestVisitDimension::keyRules(1)).
const schema = { ...json(new URL('data-prep/test_visit.v1.json', bundle)), keys: vectors.keys };
const sampleBytes = readFileSync(new URL('fixtures/test_visit_poc.source.csv', bundle));
const localMapJson = readFileSync(new URL('test-visit-local-map.json', fixtures), 'utf8');
// The catalogs of TestVisitDataPrepContribution, as the tool parses them at start.
const codeList = (aliases = {}) =>
    prep.parseCatalog({
        format: 'test-visit-codes',
        version: 1,
        id: 'test-visit-codes',
        complaints: [
            { code: 'chest_pain', name: 'Brustschmerz' },
            { code: 'fall', name: 'Sturz' },
        ],
        aliases: { complaints: aliases },
    });
const genderNames = prep.parseCatalog({
    format: 'encounter-name-list',
    version: 1,
    id: 'test-visit-gender-names',
    names: ['F', 'M'],
});

const keyFile = (hex = vectors.key) => ({
    format: 'encounter-key',
    version: 1,
    label: 'Test',
    created: '2026-11-12',
    key: hex,
    check: hex === vectors.key ? vectors.keyCheck : undefined,
});

async function run({
    bytes = sampleBytes,
    key,
    localMap = prep.emptyLocalMap(profile),
    edit,
    runProfile = profile,
    runSchema = schema,
    catalogs = {},
} = {}) {
    const { text } = prep.decodeBytes(bytes);
    const table = prep.readTable(text, runProfile.source.delimiter);
    edit?.(table);
    return prep.transform(table, {
        profile: runProfile,
        schema: runSchema,
        key: key ?? (await prep.loadKey(keyFile())),
        localMap,
        catalogs,
    });
}

function byField(result, row) {
    return Object.fromEntries(
        result.header.map((field, index) => [field, result.rows[row][index]]),
    );
}

function setCell(table, column, row, value) {
    table.rows[row][table.header.indexOf(column)] = value;
}

/** A test-local field `complaint` with the core rule type `catalog`, fed by an added column `Beschwerde`. */
function withComplaint(values) {
    return {
        runSchema: {
            ...schema,
            fields: [...schema.fields, { name: 'complaint', type: 'catalog_code' }],
        },
        runProfile: {
            ...profile,
            fields: {
                ...profile.fields,
                complaint: {
                    type: 'catalog',
                    column: 'Beschwerde',
                    catalog: 'test-visit-codes',
                    list: 'complaints',
                },
            },
        },
        edit(table) {
            table.header.push('Beschwerde');
            table.rows.forEach((row, index) => row.push(values[index] ?? ''));
        },
    };
}

describe('reading the source file', () => {
    it('reads cp1252 and UTF-8 alike and detects the profile', () => {
        const cp1252 = prep.decodeBytes(sampleBytes);
        assert.equal(cp1252.encoding, 'windows-1252');
        const utf8 = prep.decodeBytes(new TextEncoder().encode(cp1252.text));
        assert.equal(utf8.encoding, 'utf-8');
        assert.equal(utf8.text, cp1252.text);

        const table = prep.readTable(cp1252.text, ';');
        assert.equal(table.rows.length, 8);
        assert.equal(table.rows[2][5], 'männlich');
        assert.equal(prep.detectProfile(table.header, [profile]), profile);
        assert.equal(prep.detectProfile(['Fallnummer', 'Alter'], [profile]), null);
    });

    it('stops on several matching profiles, whatever their order (#1301)', () => {
        const { text } = prep.decodeBytes(sampleBytes);
        const { header } = prep.readTable(text, ';');
        const twin = { ...profile, id: 'test-visit-twin', label: 'Test twin' };
        for (const profiles of [
            [profile, twin],
            [twin, profile],
        ]) {
            assert.deepEqual(
                prep
                    .matchingProfiles(header, profiles)
                    .map((match) => match.id)
                    .sort(),
                ['test-visit-poc', 'test-visit-twin'],
            );
            assert.equal(prep.detectProfile(header, profiles), null);
        }
    });

    it('parses quoted cells with delimiters, quotes and line breaks', () => {
        assert.deepEqual(prep.parseCsv('a;b\r\n"x;1";"say ""hi"""\n"multi\nline";\n'), [
            ['a', 'b'],
            ['x;1', 'say "hi"'],
            ['multi\nline', ''],
        ]);
    });

    it('parses source timestamps with two spaces and optional seconds', () => {
        const ts = prep.parseSourceTimestamp('05.10.2026  08:17:05');
        assert.equal(prep.formatMinute(ts), '2026-10-05T08:17');
        assert.equal(prep.formatSecond(ts), '2026-10-05T08:17:05');
        assert.equal(
            prep.formatSecond(prep.parseSourceTimestamp('01.01.2027 00:00')),
            '2027-01-01T00:00:00',
        );
        assert.equal(prep.parseSourceTimestamp('31.02.2026  10:00:00'), null);
        assert.equal(prep.parseSourceTimestamp('05.10.2026'), null, 'a date alone is no timestamp');
    });
});

describe('column preview', () => {
    it('keeps, transforms and drops columns by the allow-list', () => {
        const { text } = prep.decodeBytes(sampleBytes);
        const plan = new Map(
            prep.columnPlan(prep.readTable(text).header, profile, schema).map((c) => [c.column, c]),
        );

        assert.equal(plan.get('Fallnummer').status, 'transformed');
        assert.equal(plan.get('Ankunft').status, 'transformed', 'anchor of the fingerprint');
        assert.deepEqual(plan.get('Ankunft').targets, ['visit_fingerprint', 'arrived_at']);
        assert.equal(plan.get('Alter').status, 'kept');
        assert.equal(plan.get('Geschlecht').status, 'transformed');
        assert.equal(plan.get('Patientenname').reason, 'identifying');
        assert.equal(plan.get('Geburtsdatum').reason, 'identifying');
        assert.equal(plan.get('Bemerkung').reason, 'notInProfile');
    });
});

describe('transformation of the sample', () => {
    it('writes the header of the schema version', async () => {
        const result = await run();
        assert.deepEqual(result.header, [
            'visit_fingerprint',
            'case_key',
            'arrived_at',
            'age',
            'gender',
        ]);
    });

    it('maps the first visit field by field', async () => {
        const row = byField(await run(), 0);
        assert.deepEqual(row, {
            visit_fingerprint: vectors.vectors[0].visitFingerprint,
            case_key: vectors.vectors[0].caseKey,
            arrived_at: '2026-10-05T08:17',
            age: '76',
            gender: 'F',
        });
    });

    it('skips rows by the core and by the schema module, and reports them', async () => {
        const result = await run();
        assert.equal(result.rows.length, 4);
        assert.deepEqual(result.report.skipped, {
            noCaseNumber: 1,
            noAnchor: 1,
            noAge: 1,
            noGender: 1,
            duplicate: 0,
        });
        assert.deepEqual(result.report.anchorSources, { arrival: 4 });
        assert.deepEqual(
            [result.report.firstAnchor, result.report.lastAnchor],
            ['2026-10-05T08:17', '2027-01-01T00:00'],
        );
        assert.equal(result.report.genderFromLocalMap, 0, 'the report fields of the module');
    });

    it('reports unmapped and invalid values and leaves them empty', async () => {
        const result = await run({ edit: (table) => setCell(table, 'Alter', 2, '150') });
        assert.deepEqual(result.report.unmapped, { gender: { w: 1 } });
        assert.deepEqual(result.report.invalidValues, { age: { outOfRange: 1 } });
        assert.equal(byField(result, 1).gender, '');
        assert.equal(byField(result, 2).age, '');
    });

    it('uses the rule type of the schema module with the local map', async () => {
        const result = await run({ localMap: prep.loadLocalMap(localMapJson, profile) });
        assert.equal(byField(result, 1).gender, 'F');
        assert.equal(result.report.genderFromLocalMap, 1);
        assert.deepEqual(result.report.unmapped, {});
    });

    it('names the report lines of the module by message id (#2743)', async () => {
        const result = await run({ localMap: prep.loadLocalMap(localMapJson, profile) });
        const module = prep.schemaModule('test_visit');
        assert.deepEqual(module.reportLines(result.report), [['reportGenderFromLocalMap', 1]]);
        assert.deepEqual(module.reportEmptied(result.report), [], 'the generic default');
        assert.deepEqual(prep.schemaModule('inpatient_stay').reportLines(result.report), []);
    });

    it('stops on a rule type that neither the core nor the module knows', async () => {
        const unknown = {
            ...profile,
            fields: { ...profile.fields, age: { type: 'other', column: 'Alter' } },
        };
        await assert.rejects(run({ runProfile: unknown }), /Unknown rule type "other"/);
    });
});

describe('catalogs', () => {
    it('finds the module of a catalog format and lets it sum up the catalog (#2743)', () => {
        const module = prep.catalogModule('test-visit-codes');
        assert.equal(module.id, 'test_visit');
        assert.deepEqual(module.catalogSummary(codeList()), ['catalogCodes', { complaints: 2 }]);
        assert.equal(
            prep.catalogModule('encounter-name-list'),
            null,
            'name lists belong to the core',
        );
        assert.equal(prep.catalogModule('other'), null);
    });

    it('lets the schema module parse its own catalog format', () => {
        const catalog = codeList();
        assert.equal(catalog.format, 'test-visit-codes');
        assert.deepEqual(
            catalog.complaints.map((entry) => entry.code),
            ['chest_pain', 'fall'],
        );
        assert.throws(
            () => prep.parseCatalog({ format: 'test-visit-codes', version: 1, id: 'x' }),
            /test visit code list/,
        );
        assert.throws(
            () => prep.parseCatalog({ format: 'other', version: 1 }),
            /Not a catalog of a supported format/,
        );
    });

    it('accepts only valid name lists', () => {
        const list = (data) => ({
            format: 'encounter-name-list',
            version: 1,
            id: 'x',
            names: [],
            ...data,
        });
        assert.equal(prep.parseCatalog(list({ names: ['A'] })).names[0], 'A');
        for (const invalid of [
            { version: 2 },
            { id: '' },
            { names: 'A' },
            { names: [''] },
            { names: [1] },
        ]) {
            assert.throws(
                () => prep.parseCatalog(list(invalid)),
                /name list/,
                JSON.stringify(invalid),
            );
        }
    });

    it('writes the code of a catalog value and reports unlisted values and aliases', async () => {
        const catalogs = { 'test-visit-codes': codeList({ stolpersturz: 'fall' }) };
        const result = await run({
            ...withComplaint(['Brustschmerz', 'Stolpersturz', 'Kopfweh']),
            catalogs,
        });
        assert.deepEqual(
            result.rows.slice(0, 3).map((_, index) => byField(result, index).complaint),
            ['brustschmerz', 'stolpersturz', 'kopfweh'],
        );
        assert.deepEqual(result.report.catalogAliases, { complaint: { 'Stolpersturz → fall': 1 } });
        assert.deepEqual(result.report.unlistedCatalogValues, {
            complaint: { Brustschmerz: 1, Kopfweh: 1 },
        });
    });
});

describe('fingerprints', () => {
    it('match the PHP reference vectors', async () => {
        const key = await prep.loadKey(keyFile());
        for (const vector of vectors.vectors) {
            const caseNumber = prep.caseNumberOf(vector.caseNumber);
            const anchor = prep.parseSourceTimestamp(vector.anchor);
            const values = { caseNumber, anchorSource: vector.anchorSource, anchor };
            const input = prep.keyInput(
                schema.keys.fingerprint.rule,
                schema.keys.fingerprint.parts,
                values,
            );
            assert.equal(input, vector.input);
            assert.equal(await prep.hmacHex(key.cryptoKey, input), vector.visitFingerprint);
            assert.equal(
                await prep.hmacHex(
                    key.cryptoKey,
                    prep.keyInput(schema.keys.caseKey.prefix, schema.keys.caseKey.parts, values),
                ),
                vector.caseKey,
            );
        }
    });

    it('are stable for the same input and key and change with the key', async () => {
        const first = await run();
        const second = await run();
        const column = (result) => result.rows.map((row) => row[0]);
        assert.deepEqual(column(second), column(first));

        const other = await prep.loadKey(await prep.generateKeyFile('Other', '2026-11-12'));
        const third = await run({ key: other });
        assert.equal(third.rows.length, first.rows.length);
        third.rows.forEach((row, index) => assert.notEqual(row[0], first.rows[index][0]));
    });

    it('skips a second row with the same fingerprint', async () => {
        const result = await run({ edit: (table) => table.rows.push([...table.rows[0]]) });
        assert.equal(result.report.skipped.duplicate, 1);
        assert.equal(result.rows.length, 4);
    });
});

describe('key file', () => {
    it('generates a 256-bit key with a matching check value', async () => {
        const file = await prep.generateKeyFile('  Team ZNA ', '2026-11-12');
        assert.equal(file.format, 'encounter-key');
        assert.equal(file.label, 'Team ZNA');
        assert.match(file.key, /^[0-9a-f]{64}$/);
        const key = await prep.loadKey(JSON.stringify(file));
        assert.equal(key.check, file.check);
    });

    it('computes the documented check value and rejects tampered files', async () => {
        const key = await prep.loadKey(keyFile());
        assert.equal(key.check, vectors.keyCheck);
        await assert.rejects(
            prep.loadKey({ ...keyFile(), check: 'ab'.repeat(32) }),
            /check-mismatch/,
        );
        await assert.rejects(prep.loadKey({ ...keyFile(), key: 'abcd' }), /invalid-key/);
        await assert.rejects(prep.loadKey({ format: 'other' }), /not-a-key-file/);
    });
});

describe('local map', () => {
    it('loads the sections of the schema module and counts their entries', () => {
        const loaded = prep.loadLocalMap(localMapJson, profile);
        assert.equal(loaded.label, 'Testklinik');
        assert.equal(loaded.genderCodes.get('w'), 'F');
        assert.deepEqual(loaded.counts, { genderCodes: 2 });
        assert.deepEqual(loaded.warnings, []);
        assert.deepEqual(prep.localMapSections(profile), { gender: 'genderCodes' });
    });

    it('rejects other files, other profiles and invalid targets', () => {
        const map = (data) => ({ format: 'encounter-local-map', version: 1, ...data });
        assert.throws(
            () => prep.loadLocalMap({ format: 'other', version: 1 }, profile),
            /not-a-local-map/,
        );
        assert.throws(
            () => prep.loadLocalMap(map({ profile: 'inpatient-poc' }), profile),
            /profile-mismatch/,
        );
        assert.throws(
            () => prep.loadLocalMap(map({ genderCodes: { w: 'weiblich', m: 'M' } }), profile),
            (error) =>
                error.message === 'invalid-local-map' && error.entries.join() === 'genderCodes.w',
        );
    });

    it('warns about targets the name list of a section does not contain (#1638)', () => {
        const loaded = prep.loadLocalMap(
            { format: 'encounter-local-map', version: 1, genderCodes: { d: 'X', w: 'F' } },
            profile,
            { 'test-visit-gender-names': genderNames },
        );
        assert.deepEqual(loaded.warnings, ['genderCodes.d']);
        assert.deepEqual(
            prep.localMapNames(profile, 'genderCodes', { 'test-visit-gender-names': genderNames }),
            ['F', 'M'],
        );
        assert.equal(prep.localMapNames(profile, 'genderCodes', {}), null);
    });
});

describe('local map editor', () => {
    it('turns unmapped values into a saved map that validates on reload', async () => {
        const before = await run();
        assert.equal(before.report.unmapped.gender.w, 1);

        // What the editor does with the filled-in report rows.
        let data = prep.newLocalMapData(profile, 'Synthetic test hospital');
        data = prep.setLocalMapEntry(data, 'genderCodes', 'w', 'F');
        const saved = prep.serializeLocalMap(data);
        assert.ok(saved.endsWith('}\n'));
        assert.deepEqual(JSON.parse(saved), {
            format: 'encounter-local-map',
            version: 1,
            profile: 'test-visit-poc',
            hospital: 'Synthetic test hospital',
            genderCodes: { w: 'F' },
        });

        const reloaded = prep.loadLocalMap(saved, profile);
        assert.deepEqual(reloaded.data, JSON.parse(saved));
        const after = await run({ localMap: reloaded });
        assert.equal(after.report.unmapped.gender, undefined);
        assert.equal(byField(after, 1).gender, 'F');
    });

    it('adds to a loaded map, replacing entries with the same lookup key', () => {
        const loaded = prep.loadLocalMap(localMapJson, profile);
        let data = prep.setLocalMapEntry(loaded.data, 'genderCodes', ' W ', 'X');
        data = prep.setLocalMapEntry(data, 'genderCodes', 'm', null);
        assert.deepEqual(data.genderCodes, { W: 'X' });
        assert.deepEqual(
            loaded.data.genderCodes,
            { w: 'F', m: 'M' },
            'the loaded map is not changed',
        );
        assert.throws(
            () =>
                prep.loadLocalMap(
                    prep.setLocalMapEntry(data, 'genderCodes', 'x', 'unknown'),
                    profile,
                ),
            /invalid-local-map/,
        );
        assert.throws(() => prep.setLocalMapEntry(data, 'other', 'X', 'Y'), /Unknown local map/);
    });

    it('needs step 2 only when a profile has a schema with local map sections (#2743)', () => {
        assert.equal(prep.localMapNeeded([profile]), true);
        assert.equal(prep.localMapNeeded([{ ...profile, schema: 'no_module' }]), false);
        assert.equal(prep.localMapNeeded([]), false);
    });
});

describe('content check', () => {
    it('fails for a name-like value of a column feeding the output', async () => {
        const result = await run({
            ...withComplaint(['Mustermann, Erika']),
            catalogs: { 'test-visit-codes': codeList() },
        });
        assert.equal(result.content.passed, false);
        assert.deepEqual(result.content.findings, [
            { field: 'complaint', column: 'Beschwerde', kind: 'name', count: 1, firstLine: 2 },
        ]);
    });

    it('finds date-like values and long free text in non-date fields', async () => {
        const result = await run({
            ...withComplaint([
                'geboren 01.02.1950',
                '',
                'Patient kommt seit drei Tagen mit starken Schmerzen im linken Bein und kann nicht mehr gehen',
            ]),
            catalogs: { 'test-visit-codes': codeList() },
        });
        const kinds = result.content.findings.map((finding) => `${finding.field}:${finding.kind}`);
        assert.deepEqual(kinds.sort(), ['complaint:date', 'complaint:freeText']);
    });

    it('passes for the sample', async () => {
        const result = await run();
        assert.deepEqual(result.content, { passed: true, findings: [] });
    });
});

describe('schema without module (#1301)', () => {
    it('handles the inpatient_stay test schema with its profile and schema file alone', async () => {
        const stayBase = new URL('../../Fixtures/Plugin/InpatientStay/', import.meta.url);
        const stayProfile = json(new URL('data-prep/profiles/inpatient-poc.json', stayBase));
        const staySchema = {
            ...json(new URL('data-prep/inpatient_stay.v1.json', stayBase)),
            // InpatientStayDimension::keyRules(1), pinned by EncounterKeyRulesTest.
            keys: {
                fingerprint: {
                    field: 'stay_fingerprint',
                    rule: 'inpatient-stay:v1',
                    parts: ['case_number', 'anchor'],
                },
                caseKey: { field: 'case_key', prefix: 'case:v1', parts: ['case_number'] },
            },
        };
        assert.equal(prep.schemaModule('inpatient_stay').localMap.sections.length, 0);
        const { text } = prep.decodeBytes(
            readFileSync(new URL('fixtures/inpatient_stay_poc.source.csv', stayBase)),
        );
        const result = await prep.transform(prep.readTable(text, ';'), {
            profile: stayProfile,
            schema: staySchema,
            key: await prep.loadKey(keyFile()),
            localMap: prep.emptyLocalMap(stayProfile),
        });

        assert.deepEqual(result.header, [
            'stay_fingerprint',
            'case_key',
            'admitted_at',
            'discharge_diagnosis',
            'discharged_at',
        ]);
        assert.equal(result.rows.length, 3);
        const first = Object.fromEntries(
            result.header.map((field, i) => [field, result.rows[0][i]]),
        );
        // Same case number and key as fingerprint vector 1: the same case key as the test visit.
        assert.equal(first.case_key, vectors.vectors[0].caseKey);
        assert.equal(
            first.stay_fingerprint,
            await prep.hmacHex(
                (await prep.loadKey(keyFile())).cryptoKey,
                'inpatient-stay:v1|00012345|2026-10-05T10:05:00',
            ),
        );
        assert.deepEqual(
            [first.admitted_at, first.discharge_diagnosis, first.discharged_at],
            ['2026-10-05T10:05', 'I21.4', '2026-10-12T11:00'],
        );
        assert.deepEqual(result.report.anchorSources, { admission: 3 });
        assert.equal(
            prep.exchangeFileName(result, stayProfile),
            'inpatient_stay_inpatient-poc_2026-10-05_2026-10-20.csv',
        );
    });
});

describe('export boundary (#1301)', () => {
    it('writes only the export fields of the schema version, never case number, names or unknown columns', async () => {
        let sourceValues = [];
        const result = await run({
            edit(table) {
                table.header.push('Unbekannte Spalte');
                table.rows.forEach((row) => row.push('GEHEIM-4711'));
                sourceValues = table.rows.flatMap((row) =>
                    ['Fallnummer', 'Patientenname', 'Geburtsdatum'].map(
                        (column) => row[table.header.indexOf(column)],
                    ),
                );
            },
        });
        const file = prep.buildExchangeFile(result, {
            profile,
            schema,
            toolVersion: '9.9.9',
            keyCheck: vectors.keyCheck,
        });

        assert.deepEqual(result.header, prep.exportFields(schema));
        const cells = new Set(result.rows.flat());
        for (const value of sourceValues.filter((value) => value !== '')) {
            assert.equal(cells.has(value), false, `source value "${value}" reached the export`);
        }
        assert.equal(file.includes('GEHEIM-4711'), false);
        assert.equal(file.includes('Unbekannte Spalte'), false);
    });
});

describe('exchange file', () => {
    it('starts with the manifest and the header', async () => {
        const result = await run();
        const file = prep.buildExchangeFile(result, {
            profile,
            schema,
            toolVersion: '1.0.0',
            keyCheck: vectors.keyCheck,
        });
        const lines = file.split('\n');
        assert.equal(
            lines[0],
            `#encounter-exchange;schema=test_visit;schema_version=1;profile=test-visit-poc;profile_version=1;tool=1.0.0;key_check=${vectors.keyCheck};fingerprint=test-visit:v1;rows=4`,
        );
        assert.equal(lines[1], 'visit_fingerprint;case_key;arrived_at;age;gender');
        assert.equal(lines.length, 2 + 4 + 1, 'manifest, header, four rows, final newline');
        assert.equal(
            prep.exchangeFileName(result, profile),
            'test_visit_test-visit-poc_2026-10-05_2027-01-01.csv',
        );
    });

    it('never writes dropped source values', async () => {
        const result = await run();
        const file = prep.buildExchangeFile(result, {
            profile,
            schema,
            toolVersion: '1.0.0',
            keyCheck: 'x',
        });
        for (const secret of ['Testperson', 'Testmann', '1950', '00012345', 'weiblich']) {
            assert.ok(!file.includes(secret), secret);
        }
    });
});

describe('versions', () => {
    it('compares versions and derives the update state', () => {
        assert.equal(prep.compareVersions('1.10.0', '1.9.9'), 1);
        assert.equal(prep.compareVersions('1.0', '1.0.0'), 0);
        assert.equal(
            prep.updateState('1.0.0', { version: '1.0.0', minVersion: '1.0.0' }),
            'current',
        );
        assert.equal(
            prep.updateState('1.0.0', { version: '1.1.0', minVersion: '1.0.0' }),
            'update',
        );
        assert.equal(
            prep.updateState('1.0.0', { version: '1.2.0', minVersion: '1.1.0' }),
            'blocked',
        );
    });

    it('cuts catalog codes at 64 characters without a trailing underscore', () => {
        const code = prep.catalogCode(`${'a'.repeat(63)} b`);
        assert.equal(code, 'a'.repeat(63));
        assert.match(
            prep.catalogCode(
                'Veränderter Bewusstseinszustand vollständig durch Alkoholgenuss erklärbar',
            ),
            /^[a-z0-9_]{1,64}$/,
        );
    });

    it('keeps ages from 0 to 130 and limits others to that range (#1981)', () => {
        assert.equal(prep.helpers.clampAge(0), 0);
        assert.equal(prep.helpers.clampAge(104), 104);
        assert.equal(prep.helpers.clampAge(130), 130);
        assert.equal(prep.helpers.clampAge(412), 130);
        assert.equal(prep.helpers.clampAge(-1), 0);
    });

    it('rounds half up without floating point errors', () => {
        assert.equal(prep.roundHalfUp('99.5'), '100');
        assert.equal(prep.roundHalfUp('99.49'), '99');
        assert.equal(prep.roundHalfUp('999.99'), '1000');
        assert.equal(prep.roundHalfUp('37.25', 1), '37.3');
        assert.equal(prep.roundHalfUp('0.04', 1), '0.0');
    });
});
