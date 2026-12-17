/*
 * Page logic of the offline data preparation tool (#1051). Inlined by the server after
 * data-prep-core.js; reads its configuration from the JSON block `#data-prep-config`.
 *
 * The only network requests are the update check against `config.latestUrl` and the catalogs from
 * `config.catalogUrls` (#1157), the only URLs the Content Security Policy allows. Without an answer the
 * bundled catalogs (`config.catalogs`) are used. The schema of a run follows from the detected profile
 * (`config.schemas`, #1301). Values from the source file are only ever set as text content.
 *
 * Guide (#2467): `prep.guide()` decides from a snapshot of `state` which step is done, active or
 * open and the one next action; `renderGuide()` shows it in the step bar, the "What now?" box and
 * the sections (only the active step and steps the user opened are expanded).
 */
(function (root) {
    'use strict';

    const prep = root.EncounterDataPrep;
    const doc = root.document;
    const config = JSON.parse(doc.getElementById('data-prep-config').textContent);
    const t = (key) => config.messages[key] ?? key;
    /** Text of a schema module (#2743), else the core's text of that id. */
    const ts = (schema, key) => config.schemaMessages[schema]?.[key] ?? t(key);
    const fill = (text, values) =>
        Object.entries(values).reduce(
            (result, [name, value]) => result.replaceAll(`{${name}}`, String(value)),
            text,
        );
    const $ = (id) => doc.getElementById(id);
    const PREVIEW_ROWS = 10;
    const DB_NAME = 'encounter-data-prep';
    const DB_STORE = 'keys';
    const DB_ENTRY = 'current';
    const DB_MAP_ENTRY = 'local-map';

    const state = {
        blocked: false,
        key: null,
        localMap: null,
        // Plain map data (file format) behind state.localMap, changed by the editor (#1130).
        localMapData: null,
        localMapName: null,
        mapDirty: false,
        // Check value of the key the current result was built with: a result of another key is never saved.
        resultKeyCheck: null,
        // Guide (#2467): the key came from browser storage, file name and state of the export and run.
        keyRemembered: false,
        restoring: true,
        sourceName: null,
        sourceError: false,
        running: false,
        runFailed: false,
        saved: false,
        // Steps the user expanded besides the active one; cleared when the active step changes.
        opened: new Set(),
        lastAnnounced: null,
        lastActive: null,
        profile: null,
        table: null,
        result: null,
        // MTS catalogs used for runs: the bundled copy until the server's catalog arrives (#1157).
        catalogs: Object.fromEntries(
            Object.entries(config.catalogs).map(([id, catalog]) => [
                id,
                prep.parseCatalog(catalog),
            ]),
        ),
    };

    // ------------------------------------------------------------------ DOM helpers

    function element(tag, { text, className, attrs } = {}, children = []) {
        const node = doc.createElement(tag);
        if (text !== undefined) {
            node.textContent = String(text);
        }
        if (className) {
            node.className = className;
        }
        for (const [name, value] of Object.entries(attrs ?? {})) {
            node.setAttribute(name, value);
        }
        children.forEach((child) => node.append(child));
        return node;
    }

    function show(id, visible) {
        $(id).hidden = !visible;
    }

    function status(id, text, kind = 'info') {
        const node = $(id);
        node.textContent = text;
        node.dataset.kind = kind;
        node.hidden = text === '';
    }

    function table(headers, rows) {
        return element('table', { className: 'grid' }, [
            element('thead', {}, [
                element(
                    'tr',
                    {},
                    headers.map((h) => element('th', { text: h })),
                ),
            ]),
            element(
                'tbody',
                {},
                rows.map((cells) =>
                    element(
                        'tr',
                        {},
                        cells.map((c) => element('td', { text: c })),
                    ),
                ),
            ),
        ]);
    }

    function replace(id, ...nodes) {
        $(id).replaceChildren(...nodes);
    }

    function download(content, fileName, type) {
        const url = URL.createObjectURL(new Blob([content], { type }));
        const link = element('a', { attrs: { href: url, download: fileName } });
        doc.body.append(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }

    async function readFile(input) {
        const file = input.files?.[0];
        if (!file) {
            return null;
        }
        return { name: file.name, bytes: new Uint8Array(await file.arrayBuffer()) };
    }

    function today() {
        const now = new Date();
        const pad = (n) => String(n).padStart(2, '0');
        return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
    }

    // ------------------------------------------------------------------ update check

    async function checkForUpdate() {
        try {
            const response = await fetch(config.latestUrl, {
                method: 'GET',
                mode: 'cors',
                credentials: 'omit',
                cache: 'no-store',
                referrerPolicy: 'no-referrer',
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const latest = await response.json();
            const update = prep.updateState(config.version, latest);
            if (update === 'blocked') {
                state.blocked = true;
                status('update-status', `${t('updateBlocked')} ${latest.version}`, 'error');
            } else if (update === 'update') {
                status('update-status', `${t('updateAvailable')} ${latest.version}`, 'warning');
            } else {
                status('update-status', t('updateCurrent'), 'success');
            }
            if (update !== 'current' && typeof latest.downloadUrl === 'string') {
                const link = $('update-link');
                link.href = latest.downloadUrl;
                link.hidden = false;
            }
        } catch {
            status('update-status', t('updateUnavailable'), 'info');
        }
        refresh();
    }

    // ------------------------------------------------------------------ catalogs

    /** What a catalog holds, in the words of the module that declares its format (#2743). */
    function catalogSummary(id, catalog) {
        const module = prep.catalogModule(config.catalogs[id]?.format);
        const summary = module?.catalogSummary(catalog) ?? null;
        if (summary === null) {
            return id;
        }
        const [messageId, values] = summary;
        return fill(ts(module.id, messageId), values);
    }

    async function loadCatalog() {
        const messages = await Promise.all(Object.entries(config.catalogUrls).map(loadOneCatalog));
        if (messages.length > 0) {
            const kind = messages.every((message) => message.kind === 'success')
                ? 'success'
                : 'info';
            status('catalog-status', messages.map((message) => message.text).join(' '), kind);
        }
    }

    async function loadOneCatalog([id, url]) {
        const bundled = state.catalogs[id];
        try {
            const response = await fetch(url, {
                method: 'GET',
                mode: 'cors',
                credentials: 'omit',
                cache: 'no-store',
                referrerPolicy: 'no-referrer',
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const catalog = prep.parseCatalog(await response.json());
            if (catalog.id !== id) {
                throw new Error(`Unexpected catalog "${catalog.id}".`);
            }
            state.catalogs = { ...state.catalogs, [catalog.id]: catalog };
            return {
                kind: 'success',
                text: `${t('catalogServer')} ${catalogSummary(id, catalog)}`,
            };
        } catch {
            return { kind: 'info', text: `${t('catalogBundled')} ${catalogSummary(id, bundled)}` };
        }
    }

    // ------------------------------------------------------------------ key file

    function openDb() {
        return new Promise((resolve, reject) => {
            const request = root.indexedDB.open(DB_NAME, 1);
            request.onupgradeneeded = () => request.result.createObjectStore(DB_STORE);
            request.onerror = () => reject(request.error);
            request.onsuccess = () => resolve(request.result);
        });
    }

    async function withStore(mode, action) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const transaction = db.transaction(DB_STORE, mode);
            const request = action(transaction.objectStore(DB_STORE));
            transaction.oncomplete = () => {
                db.close();
                resolve(request.result);
            };
            transaction.onerror = () => reject(transaction.error);
        });
    }

    async function rememberKey(file) {
        try {
            await withStore('readwrite', (store) => store.put(file, DB_ENTRY));
            return true;
        } catch {
            status('key-status', t('keyRememberFailed'), 'warning');
            return false;
        }
    }

    async function forgetKey() {
        try {
            await withStore('readwrite', (store) => store.delete(DB_ENTRY));
        } catch {
            // nothing remembered
        }
        $('key-remember').checked = false;
        show('key-forget', false);
    }

    async function restoreKey() {
        try {
            const file = await withStore('readonly', (store) => store.get(DB_ENTRY));
            if (file) {
                await useKey(file, { remembered: true });
            }
        } catch {
            // browser storage unavailable: the key file is loaded per run
        }
    }

    async function useKey(content, { remembered = false } = {}) {
        try {
            state.key = await prep.loadKey(content);
        } catch (error) {
            state.key = null;
            state.keyRemembered = false;
            status(
                'key-status',
                config.messages[`keyError_${error.message}`] ?? t('keyInvalid'),
                'error',
            );
            refresh();
            return;
        }
        const label = state.key.label || '—';
        status(
            'key-status',
            `${remembered ? t('keyRemembered') : t('keyLoaded')}: ${label} (${state.key.created}), ${t('keyCheck')} ${state.key.check.slice(0, 12)}…`,
            'success',
        );
        // A remembered key ticks the box; a loaded or created key leaves it as the user set it, so that
        // ticking it before loading remembers the key (onKeyFile, onGenerateKey).
        if (remembered) {
            $('key-remember').checked = true;
            show('key-forget', true);
        }
        state.keyRemembered = remembered;
        // A result built with another key has other pseudonyms: discard it and check again.
        if (state.result !== null && state.resultKeyCheck !== state.key.check) {
            invalidateResult();
        }
        refresh();
        await runWhenReady();
    }

    async function onGenerateKey() {
        const label = $('key-label').value.trim();
        if (label === '') {
            status('key-status', t('keyLabelRequired'), 'error');
            return;
        }
        const file = await prep.generateKeyFile(label, today());
        const slug = prep.catalogCode(label).replace(/_/g, '-') || 'hospital';
        download(
            `${JSON.stringify(file, null, 2)}\n`,
            `encounter-key-${slug}-${file.created}.json`,
            'application/json',
        );
        await useKey(file);
        status('key-status', `${t('keyGenerated')} ${$('key-status').textContent}`, 'success');
        await rememberIfChecked();
    }

    /** Stores the loaded key when "Remember on this computer" is ticked. */
    async function rememberIfChecked() {
        if ($('key-remember').checked && state.key && (await rememberKey(state.key.file))) {
            show('key-forget', true);
        }
    }

    async function onKeyFile(event) {
        const file = await readFile(event.target);
        if (file === null) {
            return;
        }
        await useKey(prep.decodeBytes(file.bytes).text);
        await rememberIfChecked();
    }

    async function onRememberChange(event) {
        if (!event.target.checked) {
            await forgetKey();
            return;
        }
        if (state.key && (await rememberKey(state.key.file))) {
            show('key-forget', true);
        }
    }

    // ------------------------------------------------------------------ local map

    /** Schema module of a profile (constants of the local map editor). */
    function schemaOf(profile) {
        return prep.schemaModule(profile.schema);
    }

    /** Schema of a profile as rendered by the server: fields and key rules of its version. */
    function schemaFor(profile) {
        return config.schemas[profile.schema];
    }

    /** The profile of the loaded file, else the first profile whose schema has a local map (profile order). */
    function mapProfile() {
        return (
            state.profile ??
            config.profiles.find((profile) => schemaOf(profile).localMap.sections.length > 0) ??
            config.profiles[0]
        );
    }

    /**
     * Validates map data exactly like a loaded map file (prep.loadLocalMap) and makes it the current
     * map. Returns false, with the invalid entries in `statusId`, when the data is not valid.
     */
    function useLocalMap(data, { name, statusId = 'map-status' } = {}) {
        let loaded;
        try {
            loaded = prep.loadLocalMap(data, mapProfile(), state.catalogs);
        } catch (error) {
            const details = error.entries ? ` (${error.entries.join(', ')})` : '';
            status(statusId, `${t('mapInvalid')}${details}`, 'error');
            return false;
        }
        state.localMap = loaded;
        state.localMapData = loaded.data;
        state.localMapName = name ?? state.localMapName;
        renderMapStatus();
        return true;
    }

    function renderMapStatus() {
        if (state.localMap === null) {
            status('map-status', '', 'info');
            show('map-forget', false);
            refresh();
            return;
        }
        const { counts, label, warnings } = state.localMap;
        let text = `${t('mapLoaded')}: ${label || state.localMapName || '—'} — ${t('mapDepartments')} ${counts.departments}, ${t('mapStations')} ${counts.stations}, ${t('mapDispositions')} ${counts.dispositions}`;
        if (state.mapDirty) {
            text = `${text}. ${t('mapUnsaved')}`;
        }
        // Names the import does not know: the map stays usable, those rows would be rejected (#1638).
        if (warnings.length > 0) {
            text = `${text}. ${t('mapUnknownNames')} (${warnings.join(', ')})`;
        }
        status('map-status', text, state.mapDirty || warnings.length > 0 ? 'warning' : 'success');
        refresh();
    }

    async function onLocalMap(event) {
        const file = await readFile(event.target);
        if (file === null) {
            return;
        }
        let data;
        try {
            data = JSON.parse(prep.decodeBytes(file.bytes).text);
        } catch {
            data = null;
        }
        state.mapDirty = false;
        if (!useLocalMap(data, { name: file.name })) {
            state.localMap = null;
            state.localMapData = null;
            refresh();
        } else if ($('map-remember').checked) {
            await rememberMap();
        }
        invalidateResult();
        refresh();
        await runWhenReady();
    }

    /** File name of the mappings: hospital (or key label) and today's date. */
    function mapFileName() {
        const label = state.localMapData?.hospital || state.key?.label || '';
        const slug = prep.catalogCode(label).replace(/_/g, '-') || 'hospital';
        return `encounter-local-map-${slug}-${today()}.json`;
    }

    function onSaveMap() {
        if (state.localMapData === null) {
            return;
        }
        download(prep.serializeLocalMap(state.localMapData), mapFileName(), 'application/json');
        state.mapDirty = false;
        renderMapStatus();
        status('map-edit-status', t('mapSaved'), 'success');
    }

    async function rememberMap() {
        try {
            await withStore('readwrite', (store) => store.put(state.localMapData, DB_MAP_ENTRY));
            show('map-forget', true);
            return true;
        } catch {
            status('map-edit-status', t('mapRememberFailed'), 'warning');
            return false;
        }
    }

    async function forgetMap() {
        try {
            await withStore('readwrite', (store) => store.delete(DB_MAP_ENTRY));
        } catch {
            // nothing remembered
        }
        $('map-remember').checked = false;
        show('map-forget', false);
    }

    async function restoreMap() {
        try {
            const data = await withStore('readonly', (store) => store.get(DB_MAP_ENTRY));
            if (data && useLocalMap(data, { name: t('mapRememberedName') })) {
                $('map-remember').checked = true;
                show('map-forget', true);
            }
        } catch {
            // browser storage unavailable: the map file is loaded per run
        }
    }

    async function onMapRememberChange(event) {
        if (!event.target.checked) {
            await forgetMap();
            return;
        }
        if (state.localMapData !== null) {
            await rememberMap();
        }
    }

    // ------------------------------------------------------------------ local map editor

    /** Input controls for one unmapped value of a map section; values are read back by onApplyMap. */
    function mapEditor(section, value) {
        const attrs = { 'data-section': section, 'data-value': value };
        const option = (code, label) => element('option', { text: label, attrs: { value: code } });
        const names = prep.localMapNames(mapProfile(), section, state.catalogs);
        if (names !== null) {
            // Only names the import resolves can be chosen (#1638).
            return element(
                'select',
                {
                    className: 'map-edit',
                    attrs: { ...attrs, 'aria-label': `${t('mapEditDepartment')}: ${value}` },
                },
                [option('', '—'), ...names.map((name) => option(name, name))],
            );
        }
        if (section === 'departments') {
            const input = element('input', {
                className: 'map-edit',
                attrs: {
                    ...attrs,
                    type: 'text',
                    maxlength: '64',
                    autocomplete: 'off',
                    'aria-label': `${t('mapEditDepartment')}: ${value}`,
                    placeholder: t('mapEditDepartment'),
                },
            });
            input.addEventListener('input', () => {
                const name = input.value;
                input.dataset.invalid = String(
                    name !== '' && !schemaOf(mapProfile()).isDepartmentName(name),
                );
            });
            return input;
        }
        if (section === 'stations') {
            return element(
                'select',
                {
                    className: 'map-edit',
                    attrs: { ...attrs, 'aria-label': `${t('mapEditCareLevel')}: ${value}` },
                },
                [
                    option('', '—'),
                    ...schemaOf(mapProfile()).CARE_LEVELS.map((level) =>
                        option(level, t(`careLevel_${level}`)),
                    ),
                ],
            );
        }
        const disposition = element(
            'select',
            {
                className: 'map-edit',
                attrs: { ...attrs, 'aria-label': `${t('mapEditDisposition')}: ${value}` },
            },
            [
                option('', '—'),
                ...schemaOf(mapProfile()).DISPOSITIONS.map((code) =>
                    option(code, t(`disposition_${code}`)),
                ),
            ],
        );
        const careLevel = element(
            'select',
            {
                className: 'map-edit-care-level',
                attrs: { 'aria-label': `${t('mapEditCareLevel')}: ${value}`, disabled: '' },
            },
            [
                option('', t('mapEditCareLevelNone')),
                ...schemaOf(mapProfile()).CARE_LEVELS.map((level) =>
                    option(level, t(`careLevel_${level}`)),
                ),
            ],
        );
        disposition.addEventListener('change', () => {
            const allowed = schemaOf(mapProfile()).CARE_LEVEL_DISPOSITIONS.includes(
                disposition.value,
            );
            careLevel.disabled = !allowed;
            if (!allowed) {
                careLevel.value = '';
            }
        });
        return element('span', { className: 'map-edit-pair' }, [disposition, careLevel]);
    }

    function unmappedTable(unmapped) {
        const sections = prep.localMapSections(state.profile);
        const rows = Object.entries(unmapped).flatMap(([field, values]) =>
            Object.entries(values).map(([value, n]) => ({ field, value, n })),
        );
        const editable = rows.some(({ field }) => sections[field] !== undefined);
        const headers = [t('reportField'), t('reportValue'), t('reportCount')];
        if (editable) {
            headers.push(t('mapEditColumn'));
        }
        const body = rows.map(({ field, value, n }) => {
            const cells = [field, value, n].map((c) => element('td', { text: c }));
            if (editable) {
                const section = sections[field];
                cells.push(
                    element(
                        'td',
                        {},
                        section === undefined
                            ? [element('span', { className: 'muted', text: t('mapEditProfile') })]
                            : [mapEditor(section, value)],
                    ),
                );
            }
            return element('tr', {}, cells);
        });
        const nodes = [
            element('table', { className: 'grid', attrs: { id: 'unmapped-table' } }, [
                element('thead', {}, [
                    element(
                        'tr',
                        {},
                        headers.map((h) => element('th', { text: h })),
                    ),
                ]),
                element('tbody', {}, body),
            ]),
        ];
        if (editable) {
            const apply = element('button', {
                text: t('mapApply'),
                attrs: { type: 'button', id: 'map-apply' },
            });
            apply.addEventListener('click', onApplyMap);
            nodes.push(
                element('p', { className: 'hint', text: t('mapEditHint') }),
                element('div', { className: 'row' }, [apply]),
            );
        }
        return nodes;
    }

    /** Collects the filled-in assignments of the report as `[section, source, target]` entries. */
    function collectMapEdits() {
        const edits = [];
        for (const control of doc.querySelectorAll('#unmapped-table .map-edit')) {
            const { section, value } = control.dataset;
            const chosen = control.value.trim() === '' ? '' : control.value;
            if (chosen === '') {
                continue;
            }
            if (section === 'dispositions') {
                const careLevel = control.parentElement.querySelector('.map-edit-care-level').value;
                edits.push([
                    section,
                    value,
                    careLevel === '' ? { disposition: chosen } : { disposition: chosen, careLevel },
                ]);
            } else {
                edits.push([section, value, chosen]);
            }
        }
        return edits;
    }

    async function onApplyMap() {
        const edits = collectMapEdits();
        if (edits.length === 0) {
            status('map-edit-status', t('mapEditNothing'), 'info');
            return;
        }
        let data = state.localMapData ?? prep.newLocalMapData(mapProfile(), state.key?.label ?? '');
        for (const [section, source, target] of edits) {
            data = prep.setLocalMapEntry(data, section, source, target);
        }
        const previous = state.mapDirty;
        state.mapDirty = true;
        if (!useLocalMap(data, { statusId: 'map-edit-status' })) {
            state.mapDirty = previous;
            return;
        }
        if ($('map-remember').checked) {
            await rememberMap();
        }
        await onRun();
        status(
            'map-edit-status',
            `${t('mapApplied')} ${edits.length}. ${t('mapUnsaved')}`,
            'warning',
        );
    }

    // ------------------------------------------------------------------ source file

    async function onSourceFile(event) {
        const file = await readFile(event.target);
        state.profile = null;
        state.table = null;
        state.sourceName = file?.name ?? null;
        state.sourceError = false;
        invalidateResult();
        replace('column-preview');
        if (file === null) {
            refresh();
            return;
        }
        const { text, encoding } = prep.decodeBytes(file.bytes);
        const firstLine = prep.parseCsv(text.slice(0, 20000), ';')[0] ?? [];
        const header = firstLine.map((name) => name.replace(/\s+/g, ' ').trim());
        const matches = prep.matchingProfiles(header, config.profiles);
        if (matches.length !== 1) {
            // Several matching profiles stop the export: the order of the profiles must not decide (#1301).
            status(
                'source-status',
                matches.length === 0
                    ? t('profileUnknown')
                    : t('profileAmbiguous').replace(
                          '{profiles}',
                          matches.map((match) => `${match.label} v${match.version}`).join(', '),
                      ),
                'error',
            );
            state.sourceError = true;
            refresh();
            return;
        }
        const profile = matches[0];
        state.profile = profile;
        state.table = prep.readTable(text, profile.source.delimiter);
        status(
            'source-status',
            `${t('profileDetected')}: ${profile.label} v${profile.version} — ${state.table.rows.length} ${t('rows')}, ${encoding}`,
            'success',
        );
        renderColumnPlan(prep.columnPlan(state.table.header, profile, schemaFor(profile)));
        refresh();
        await runWhenReady();
    }

    function renderColumnPlan(plan) {
        const rows = plan.map((entry) => {
            const detail =
                entry.status === 'dropped'
                    ? [
                          t(`reason_${entry.reason}`),
                          entry.usedFor.length ? `${t('usedFor')} ${entry.usedFor.join(', ')}` : '',
                      ]
                          .filter(Boolean)
                          .join(' — ')
                    : entry.targets.join(', ');
            return [entry.column, t(`status_${entry.status}`), detail];
        });
        const counts = ['kept', 'transformed', 'dropped'].map(
            (kind) =>
                `${t(`status_${kind}`)}: ${plan.filter((entry) => entry.status === kind).length}`,
        );
        replace(
            'column-preview',
            element('p', { text: counts.join(' · ') }),
            table([t('columnSource'), t('columnStatus'), t('columnTarget')], rows),
        );
    }

    // ------------------------------------------------------------------ run and save

    function invalidateResult() {
        state.result = null;
        state.resultKeyCheck = null;
        state.saved = false;
        state.runFailed = false;
        $('content-ack').checked = false;
        replace('report');
        replace('content-check');
        replace('output-preview');
        status('map-edit-status', '', 'info');
        show('result-section', false);
        show('upload-saved', false);
    }

    async function onRun() {
        if (!canRun()) {
            return;
        }
        $('run').disabled = true;
        state.running = true;
        state.runFailed = false;
        refresh();
        status('run-status', t('running'), 'info');
        const key = state.key;
        try {
            state.result = await prep.transform(state.table, {
                profile: state.profile,
                schema: schemaFor(state.profile),
                key,
                localMap: state.localMap ?? prep.emptyLocalMap(),
                catalogs: state.catalogs,
            });
            state.resultKeyCheck = key.check;
            status('run-status', '', 'info');
            renderResult(state.result);
        } catch (error) {
            state.result = null;
            state.runFailed = true;
            status('run-status', `${t('runFailed')}: ${error.message}`, 'error');
        }
        state.running = false;
        state.saved = false;
        refresh();
    }

    /** Checks the export as soon as key and export are there and it has not been checked (#2467). */
    async function runWhenReady() {
        if (canRun() && state.result === null && !state.running && !state.runFailed) {
            await onRun();
        }
    }

    function renderResult({ header, rows, report, content }) {
        const profile = state.profile;
        const module = schemaOf(profile);
        const { anchors } = profile.keys;
        const skipped = Object.entries(report.skipped).filter(([, n]) => n > 0);
        const skippedLabel = (reason) =>
            reason === 'noAnchor'
                ? fill(t('skipped_noAnchor'), {
                      columns: anchors.map(({ column }) => `„${column}“`).join(', '),
                  })
                : ts(profile.schema, `skipped_${reason}`);
        const summary = [
            [t('reportRowsRead'), report.rowsRead],
            [t('reportRowsWritten'), report.rowsWritten],
            ...skipped.map(([reason, n]) => [skippedLabel(reason), n]),
            // Which anchor column gave the time, only when the profile has a fallback.
            ...(anchors.length > 1
                ? anchors.map(({ source, column }, index) => [
                      fill(t(index === 0 ? 'reportAnchor' : 'reportAnchorFallback'), { column }),
                      report.anchorSources[source],
                  ])
                : []),
            ...module.reportLines(report).map(([id, value]) => [ts(profile.schema, id), value]),
            [t('reportPeriod'), `${report.firstAnchor ?? '—'} – ${report.lastAnchor ?? '—'}`],
        ];
        const emptied = [];
        for (const [bucket, label] of [
            ...module.reportEmptied(report).map(([id, bucket]) => [bucket, ts(profile.schema, id)]),
            [report.invalidValues, t('reportInvalidValues')],
        ]) {
            for (const [field, reasons] of Object.entries(bucket)) {
                for (const [reason, n] of Object.entries(reasons)) {
                    emptied.push([label, field, t(`invalid_${reason}`), n]);
                }
            }
        }
        const listRows = (bucket) =>
            Object.entries(bucket).flatMap(([field, values]) =>
                Object.entries(values).map(([value, n]) => [field, value, n]),
            );
        const unlisted = listRows(report.unlistedCatalogValues);
        const aliases = listRows(report.catalogAliases);
        replace(
            'report',
            table([t('reportItem'), t('reportCount')], summary),
            element('h3', { text: t('reportEmptiedTitle') }),
            emptied.length
                ? table(
                      [t('reportKind'), t('reportField'), t('reportReason'), t('reportCount')],
                      emptied,
                  )
                : element('p', { text: t('none') }),
            // Catalog values only for a profile that reads a field through a catalog.
            ...(Object.values(profile.fields).some((rule) => rule.type === 'catalog')
                ? [
                      element('h3', { text: t('reportUnlistedTitle') }),
                      element('p', { className: 'hint', text: t('reportUnlistedHint') }),
                      unlisted.length
                          ? table([t('reportField'), t('reportValue'), t('reportCount')], unlisted)
                          : element('p', { text: t('none') }),
                      element('h3', { text: t('reportAliasesTitle') }),
                      element('p', { className: 'hint', text: t('reportAliasesHint') }),
                      aliases.length
                          ? table([t('reportField'), t('reportValue'), t('reportCount')], aliases)
                          : element('p', { text: t('none') }),
                  ]
                : []),
        );

        // Mapping loop (#2467): unmapped values get their own sub-step; assigning reruns the check.
        const hasUnmapped = Object.keys(report.unmapped).length > 0;
        replace('assign-table', ...(hasUnmapped ? unmappedTable(report.unmapped) : []));
        show('assign', hasUnmapped);
        renderSummary(report, content);

        replace(
            'content-check',
            content.passed
                ? element('p', {
                      className: 'status',
                      text: t('contentPassed'),
                      attrs: { 'data-kind': 'success' },
                  })
                : element('div', {}, [
                      element('p', {
                          className: 'status',
                          text: t('contentFailed'),
                          attrs: { 'data-kind': 'error' },
                      }),
                      table(
                          [
                              t('reportField'),
                              t('columnSource'),
                              t('reportKind'),
                              t('reportCount'),
                              t('firstLine'),
                          ],
                          content.findings.map((f) => [
                              f.field,
                              f.column ?? '—',
                              t(`content_${f.kind}`),
                              f.count,
                              f.firstLine,
                          ]),
                      ),
                  ]),
        );
        show('content-ack-row', !content.passed);

        replace(
            'output-preview',
            element('p', {
                text: `${t('previewOf')} ${Math.min(PREVIEW_ROWS, rows.length)} / ${rows.length}`,
            }),
            element('div', { className: 'scroll' }, [table(header, rows.slice(0, PREVIEW_ROWS))]),
        );
        show('result-section', true);
    }

    /** The result as a summary first (#2467): visits written, rows skipped, unmapped values, content check. */
    function renderSummary(report, content) {
        const skipped = Object.values(report.skipped).reduce((sum, n) => sum + n, 0);
        const unmapped = unmappedCount();
        const tile = (value, label, kind = '') =>
            element('div', { className: 'tile', attrs: kind ? { 'data-kind': kind } : {} }, [
                element('b', { text: value }),
                element('span', { text: label }),
            ]);
        replace(
            'result-summary',
            tile(
                number(report.rowsWritten),
                t('tileWritten'),
                report.rowsWritten > 0 ? 'success' : 'error',
            ),
            tile(number(skipped), t('tileSkipped')),
            tile(number(unmapped), t('tileUnmapped'), unmapped > 0 ? 'warning' : 'success'),
            content.passed
                ? tile('\u2713', t('tileContentPassed'), 'success')
                : tile('!', t('tileContentFailed'), 'error'),
        );
    }

    function onSave() {
        if (!canSave()) {
            return;
        }
        const file = prep.buildExchangeFile(state.result, {
            profile: state.profile,
            schema: schemaFor(state.profile),
            toolVersion: config.version,
            keyCheck: state.key.check,
        });
        download(
            file,
            prep.exchangeFileName(state.result, state.profile),
            'text/csv;charset=utf-8',
        );
        status('save-status', t('saved'), 'success');
        state.saved = true;
        $('upload-saved').textContent = t('uploadSaved')
            .replace('{file}', prep.exchangeFileName(state.result, state.profile))
            .replace('{rows}', number(state.result.rows.length));
        show('upload-saved', true);
        refresh();
    }

    // ------------------------------------------------------------------ state

    function canRun() {
        return (
            !state.blocked && state.key !== null && state.table !== null && state.profile !== null
        );
    }

    function canSave() {
        return (
            canRun() &&
            state.result !== null &&
            state.resultKeyCheck === state.key.check &&
            state.result.rows.length > 0 &&
            (state.result.content.passed || $('content-ack').checked)
        );
    }

    function refresh() {
        $('run').disabled = !canRun();
        $('save').disabled = !canSave();
        $('map-save').disabled = state.localMapData === null;
        renderGuide();
    }

    // ------------------------------------------------------------------ guide (#2467)

    const number = (n) => Number(n).toLocaleString(doc.documentElement.lang || undefined);

    /**
     * Number of distinct unmapped values of the current result; with `assignable`, only those of fields the
     * mappings can cover (the others need a new profile version and stay in the report).
     */
    function unmappedCount({ assignable = false } = {}) {
        const sections = state.profile ? prep.localMapSections(state.profile) : {};
        return Object.entries(state.result?.report.unmapped ?? {})
            .filter(([field]) => !assignable || sections[field] !== undefined)
            .reduce((sum, [, values]) => sum + Object.keys(values).length, 0);
    }

    function guideState() {
        const checked = state.result !== null;
        return prep.guide({
            blocked: state.blocked,
            key: state.key !== null,
            remembered: state.keyRemembered,
            map: state.localMap === null ? 'none' : state.mapDirty ? 'unsaved' : 'loaded',
            source: state.sourceError ? 'error' : state.table !== null ? 'loaded' : 'none',
            check: state.running
                ? 'running'
                : state.runFailed
                  ? 'failed'
                  : checked
                    ? 'done'
                    : 'none',
            rows: state.result?.rows.length ?? 0,
            unmapped: unmappedCount({ assignable: true }),
            contentPassed: state.result?.content.passed ?? true,
            acknowledged: $('content-ack').checked,
            saved: state.saved,
        });
    }

    function stepSummary(step) {
        if (step === 'key') {
            return state.key ? $('key-status').textContent : '';
        }
        if (step === 'map') {
            return state.localMap ? $('map-status').textContent : t('summaryMapNone');
        }
        if (step === 'source') {
            return state.table
                ? `${state.sourceName ?? ''} · ${$('source-status').textContent}`
                : '';
        }
        if (step === 'check' && state.result) {
            const { report } = state.result;
            const skipped = Object.values(report.skipped).reduce((sum, n) => sum + n, 0);
            return t('summaryCheck')
                .replace('{written}', number(report.rowsWritten))
                .replace('{skipped}', number(skipped))
                .replace('{unmapped}', number(unmappedCount()));
        }
        if (step === 'save' && state.saved) {
            return t('summarySaved').replace(
                '{file}',
                prep.exchangeFileName(state.result, state.profile),
            );
        }
        return '';
    }

    const NEXT_KIND = {
        blocked: 'error',
        checkFailed: 'error',
        sourceError: 'warning',
        noRows: 'warning',
        content: 'warning',
        unmapped: 'warning',
        mapUnsaved: 'warning',
        upload: 'success',
    };

    function renderGuide() {
        if (state.restoring) {
            return;
        }
        const g = guideState();
        if (g.active !== state.lastActive) {
            // Finished steps collapse on their own; the user's opened steps close with them.
            state.opened.clear();
            state.lastActive = g.active;
        }
        prep.GUIDE_STEPS.forEach((step, index) => {
            const stepState = g.steps[step];
            const active = step === g.active;
            const expanded = active || state.opened.has(step);
            const bar = doc.querySelector(`#stepbar [data-step-target="${step}"]`);
            bar.dataset.state = stepState;
            if (active) {
                bar.setAttribute('aria-current', 'step');
            } else {
                bar.removeAttribute('aria-current');
            }
            const label =
                active && stepState !== 'warning'
                    ? 'active'
                    : step === 'upload' && stepState === 'open'
                      ? 'outside'
                      : stepState;
            bar.querySelector('.state').textContent = t(`stepState_${label}`);
            bar.querySelector('.ico').textContent =
                stepState === 'done' ? '\u2713' : stepState === 'warning' ? '!' : String(index + 1);

            const section = $(`step-${step}`);
            section.dataset.state = stepState;
            section.dataset.active = String(active);
            section.dataset.collapsed = String(!expanded);
            $(`${step}-body`).hidden = !expanded;
            const summary = $(`${step}-summary`);
            if (summary) {
                summary.textContent = expanded ? '' : stepSummary(step);
            }
            const toggle = section.querySelector('.step-toggle');
            toggle.hidden = active;
            toggle.setAttribute('aria-expanded', String(expanded));
            toggle.textContent = expanded
                ? t('stepHide')
                : stepState === 'done' || stepState === 'warning'
                  ? t('stepChange')
                  : t('stepShow');
        });
        show('map-first', state.localMap === null);

        const { message, action, secondary } = g.next;
        const what = t(`next_${message}_what`).replace(
            '{count}',
            number(unmappedCount({ assignable: true })),
        );
        $('next').dataset.kind = NEXT_KIND[message] ?? 'info';
        $('next-what').textContent = what;
        $('next-why').textContent = t(`next_${message}_why`);
        const primary = $('next-action');
        primary.hidden = action === null;
        primary.dataset.action = action ?? '';
        primary.textContent = action === null ? '' : t(`action_${action}`);
        const other = $('next-secondary');
        other.hidden = secondary === null;
        other.dataset.action = secondary ?? '';
        other.textContent = secondary === null ? '' : t(`action_${secondary}`);
        show('next', true);

        // Result decision, notice and the files of the save step (#2467).
        const assignable = unmappedCount({ assignable: true });
        show('result-decision', state.result !== null && assignable > 0 && !state.saved);
        $('decision-assign-title').textContent = t('decisionAssignTitle').replace(
            '{count}',
            number(assignable),
        );
        $('decision-save').disabled = !canSave();
        show('map-banner', state.mapDirty);
        show('save-map-row', state.mapDirty);
        $('save-map-name').textContent = state.localMapData === null ? '' : mapFileName();
        $('save-file-name').textContent =
            state.result && state.profile ? prep.exchangeFileName(state.result, state.profile) : '';

        $('run-missing').textContent = g.missing.run ? t(`missing_${g.missing.run}`) : '';
        $('save-missing').textContent = g.missing.save ? t(`missing_${g.missing.save}`) : '';

        // Announce a new step or next action once, not on every refresh.
        const announced = `${g.active}|${message}`;
        if (announced !== state.lastAnnounced) {
            state.lastAnnounced = announced;
            const index = prep.GUIDE_STEPS.indexOf(g.active);
            const step =
                index < 0
                    ? ''
                    : `${t('stepOf')
                          .replace('{n}', String(index + 1))
                          .replace('{total}', String(prep.GUIDE_STEPS.length))
                          .replace(
                              '{name}',
                              doc.querySelector(`#stepbar [data-step-target="${g.active}"] .name`)
                                  .textContent,
                          )}. `;
            $('announce').textContent = `${step}${what}`;
        }
    }

    /** Expands a step and moves the focus to its heading. */
    function openStep(step) {
        state.opened.add(step);
        renderGuide();
        $(`step-${step}`).querySelector('h2').focus();
    }

    function onToggleStep(event) {
        const step = event.target.closest('section.step').dataset.step;
        if (state.opened.has(step)) {
            state.opened.delete(step);
            renderGuide();
        } else {
            openStep(step);
        }
    }

    function focusControl(step, control) {
        state.opened.add(step);
        renderGuide();
        if (control) {
            control.scrollIntoView({ block: 'center' });
            control.focus();
        }
    }

    const ACTIONS = {
        loadKey: () => $('key-file').click(),
        loadSource: () => $('source-file').click(),
        run: onRun,
        acknowledge: () => focusControl('save', $('content-ack')),
        assign: () => focusControl('check', doc.querySelector('#unmapped-table .map-edit')),
        saveMap: onSaveMap,
        save: onSave,
        update: () => $('update-link').click(),
        openUpload: () => $('upload-link').click(),
    };

    function onNextAction(event) {
        ACTIONS[event.currentTarget.dataset.action]?.();
    }

    function init() {
        $('key-generate').addEventListener('click', onGenerateKey);
        $('key-file').addEventListener('change', onKeyFile);
        $('key-remember').addEventListener('change', onRememberChange);
        $('key-forget').addEventListener('click', forgetKey);
        $('map-file').addEventListener('change', onLocalMap);
        $('map-save').addEventListener('click', onSaveMap);
        $('map-remember').addEventListener('change', onMapRememberChange);
        $('map-forget').addEventListener('click', forgetMap);
        $('source-file').addEventListener('change', onSourceFile);
        $('run').addEventListener('click', onRun);
        $('save').addEventListener('click', onSave);
        $('content-ack').addEventListener('change', refresh);
        $('next-action').addEventListener('click', onNextAction);
        $('decision-assign').addEventListener('click', ACTIONS.assign);
        $('decision-save').addEventListener('click', onSave);
        $('map-banner-save').addEventListener('click', onSaveMap);
        $('save-map').addEventListener('click', onSaveMap);
        $('next-secondary').addEventListener('click', onNextAction);
        doc.querySelectorAll('.step-toggle').forEach((toggle) =>
            toggle.addEventListener('click', onToggleStep),
        );
        doc.querySelectorAll('#stepbar [data-step-target]').forEach((bar) =>
            bar.addEventListener('click', () => openStep(bar.dataset.stepTarget)),
        );
        refresh();
        // The guide waits for remembered key and map: a routine run starts at the export (#2467).
        Promise.all([restoreKey(), restoreMap()]).finally(() => {
            state.restoring = false;
            refresh();
        });
        checkForUpdate();
        loadCatalog();
    }

    init();
})(globalThis);
