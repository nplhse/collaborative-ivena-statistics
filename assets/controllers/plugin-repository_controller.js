import { Controller } from '@hotwired/stimulus';
import {
    EDITORIAL_FIELDS,
    REPOSITORY_FIELDS,
    repositoryChanges,
    repositorySummary,
} from '../page-editor/repository-info.js';

/*
 * Button "Get info from GitHub" of an entry in the plugins block. It asks the server once per click and fills the fields
 * of the entry; the values are stored with the page.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['address', 'button', 'message', 'summary'];

    static values = {
        url: String,
        labels: Object,
    };

    connect() {
        this.renderSummary();
    }

    async load() {
        const address = this.addressTarget.value.trim();
        this.showMessage('');
        this.buttonTarget.disabled = true;

        try {
            const response = await fetch(
                `${this.urlValue}?${new URLSearchParams({ address }).toString()}`,
                { headers: { Accept: 'application/json' }, credentials: 'same-origin' },
            );
            const result = await response.json();
            // The address may have changed while the request was running.
            if (address !== this.addressTarget.value.trim()) {
                return;
            }

            if (!response.ok) {
                this.showMessage(result.error ?? this.labelsValue.failed);

                return;
            }

            this.write(repositoryChanges(this.read(EDITORIAL_FIELDS), result));
        } catch {
            this.showMessage(this.labelsValue.failed);
        } finally {
            this.buttonTarget.disabled = false;
        }
    }

    /** Topics, release and license belong to the former address. */
    clear() {
        this.showMessage('');
        this.write(Object.fromEntries(REPOSITORY_FIELDS.map((field) => [field, ''])));
    }

    read(fields) {
        return Object.fromEntries(fields.map((field) => [field, this.field(field)?.value ?? '']));
    }

    write(values) {
        Object.entries(values).forEach(([name, value]) => {
            const field = this.field(name);
            if (!field || field.value === value) {
                return;
            }

            field.value = value;
            // Updates the header of the entry and starts the autosave of the draft.
            field.dispatchEvent(new Event('input', { bubbles: true }));
        });
        // The autosave ignores hidden fields, so the address reports the change.
        this.addressTarget.dispatchEvent(new Event('change', { bubbles: true }));
        this.renderSummary();
    }

    field(name) {
        return this.element.querySelector(`[name$="[${name}]"]`);
    }

    renderSummary() {
        const text = repositorySummary(this.read(REPOSITORY_FIELDS), this.labelsValue, (date) =>
            new Date(`${date}T00:00:00`).toLocaleDateString(
                document.documentElement.lang || undefined,
            ),
        );
        this.summaryTarget.textContent = text;
        this.summaryTarget.hidden = '' === text;
    }

    showMessage(text) {
        this.messageTarget.textContent = text;
        this.messageTarget.hidden = '' === text;
    }
}
