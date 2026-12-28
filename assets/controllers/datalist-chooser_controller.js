import { Controller } from '@hotwired/stimulus';
import { findDatalistOption } from '../lib/find-datalist-option.js';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        listId: String,
        hiddenSelector: String,
        // false: text that matches no option is allowed (and sent as typed); only exact matches select an option.
        strict: { type: Boolean, default: true },
        invalidMessage: String,
    };

    connect() {
        this.hidden = document.querySelector(this.hiddenSelectorValue);
        this.listEl = document.getElementById(this.listIdValue);

        this.onInput = this.onInput.bind(this);
        this.onBlur = this.onBlur.bind(this);
        this.element.addEventListener('input', this.onInput);
        this.element.addEventListener('blur', this.onBlur);
    }

    disconnect() {
        this.element.removeEventListener('input', this.onInput);
        this.element.removeEventListener('blur', this.onBlur);
    }

    onInput() {
        this.sync(false);
    }
    onBlur() {
        this.sync(true);
    }

    sync(allowPrefix) {
        if (!this.hidden || !this.listEl) return;

        const match = findDatalistOption(
            Array.from(this.listEl.options),
            this.element.value,
            allowPrefix && this.strictValue,
        );

        if (match) {
            if (allowPrefix) {
                this.element.value = match.value;
            }
            this.hidden.value = match.dataset.id || '';
            this.element.setCustomValidity('');
        } else {
            this.hidden.value = '';
            this.element.setCustomValidity(this.strictValue ? this.invalidMessageValue : '');
        }
    }
}
