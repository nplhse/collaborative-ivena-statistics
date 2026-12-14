import { Controller } from '@hotwired/stimulus';

import { keptSearchFieldAction, searchValueFromUrl } from '../lib/kept-search-field.js';

/*
 * Search field inside a DataTable that a Turbo frame reloads (#954).
 *
 * The form carries `data-turbo-permanent` and an id, so a frame reload keeps it with its focus, caret and the
 * characters typed while a request runs. A kept field does not see when another navigation changes the search
 * (for example removing the search badge); after each frame render it takes the search from the response unless
 * the user typed on since the last submit (rules in `assets/lib/kept-search-field.js`).
 */
export default class extends Controller {
    static targets = ['input'];

    connect() {
        this.onFrameRender = this.syncFromResponse.bind(this);
        this.onSubmit = this.rememberSubmitted.bind(this);
        document.addEventListener('turbo:frame-render', this.onFrameRender);
        this.element.addEventListener('submit', this.onSubmit);
        // Turbo moves the kept form into the new frame content, which reconnects this controller: keep the value.
        this.submittedValue ??= this.hasInputTarget ? this.inputTarget.value : '';
    }

    disconnect() {
        document.removeEventListener('turbo:frame-render', this.onFrameRender);
        this.element.removeEventListener('submit', this.onSubmit);
    }

    rememberSubmitted() {
        if (this.hasInputTarget) {
            this.submittedValue = this.inputTarget.value;
        }
    }

    syncFromResponse(event) {
        const url = event.detail?.fetchResponse?.response?.url;
        if (!this.hasInputTarget || !url || !event.target.contains(this.element)) {
            return;
        }

        const responseValue = searchValueFromUrl(url, this.inputTarget.name, window.location.href);
        const action = keptSearchFieldAction({
            fieldValue: this.inputTarget.value,
            submittedValue: this.submittedValue,
            responseValue,
        });

        if (action === 'take') {
            this.inputTarget.value = responseValue;
            this.submittedValue = responseValue;
        }
    }
}
