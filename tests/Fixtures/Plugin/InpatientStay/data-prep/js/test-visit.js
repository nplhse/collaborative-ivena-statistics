/*
 * Schema module `test_visit` of the test bundle (#2731): uses the module hooks of the data preparation tool core
 * (data-prep-core.js), so the core is tested without the ED visit plugin. Age and gender are required (skip reasons),
 * gender can come from the hospital's local map (section `genderCodes`, rule type `localCode`), and the catalog format
 * `test-visit-codes` is checked by this module. Loaded after the core, before the app.
 */
(function (root) {
    'use strict';

    const prep = root.EncounterDataPrep;
    const { lookupKey, mapCode, count } = prep.helpers;

    const CATALOG_FORMAT = 'test-visit-codes';
    const GENDER_CODES = ['M', 'F', 'X'];

    /** A code list as the test bundle bundles it: `id`, `complaints` (a list of `{code, name}`) and `aliases`. */
    function parseCatalog(payload) {
        const { id, complaints } = payload ?? {};
        if (
            payload?.version !== 1 ||
            typeof id !== 'string' ||
            id === '' ||
            !Array.isArray(complaints) ||
            complaints.some(
                (entry) => typeof entry?.code !== 'string' || typeof entry?.name !== 'string',
            )
        ) {
            throw new Error('Not a valid test visit code list.');
        }
        return Object.freeze({
            format: CATALOG_FORMAT,
            id,
            complaints: Object.freeze(complaints.map((entry) => Object.freeze({ ...entry }))),
            aliases: Object.freeze({ complaints: { ...(payload.aliases?.complaints ?? {}) } }),
        });
    }

    prep.registerSchema('test_visit', {
        catalogFormat: CATALOG_FORMAT,
        parseCatalog,

        skipReasons: ['noAge', 'noGender'],
        report() {
            return { genderFromLocalMap: 0 };
        },
        reportLines: (report) => [['reportGenderFromLocalMap', report.genderFromLocalMap]],
        catalogSummary: (catalog) => ['catalogCodes', { complaints: catalog.complaints.length }],

        beforeKeys({ row, cell, profile }) {
            if (cell(row, profile.fields.age.column) === '') {
                return 'noAge';
            }
            return cell(row, profile.fields.gender.column) === '' ? 'noGender' : null;
        },

        ruleTypes: {
            /** A code from the hospital's local map first, else from the profile. */
            localCode(name, rule, raw, { out, report, localMap }) {
                const local = localMap.genderCodes.get(lookupKey(raw));
                if (local !== undefined) {
                    out[name] = local;
                    report.genderFromLocalMap++;
                    return;
                }
                const code = mapCode(rule, raw);
                if (code === undefined) {
                    count(report.unmapped, name, raw);
                    return;
                }
                out[name] = code;
            },
        },

        localMapFields: ['gender'],
        localMap: {
            sections: [
                {
                    name: 'genderCodes',
                    valid: (target) => GENDER_CODES.includes(target),
                    catalog: 'test-visit-gender-names',
                },
            ],
            reportSections() {
                return { gender: 'genderCodes' };
            },
        },
    });
})(globalThis);
