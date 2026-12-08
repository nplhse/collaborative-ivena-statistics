import { Controller } from '@hotwired/stimulus';

/*
 * Search field inside a DataTable that a Turbo frame reloads (#954).
 *
 * The form carries `data-turbo-permanent` and an id, so a frame reload keeps it: focus, caret and characters typed
 * while the request runs stay. After each frame render the field is compared with the search the response shows:
 * - when the field differs from the value submitted last, the user typed on during the request. Turbo moves the kept
 *   form into the new frame content, which reconnects its controllers and drops a pending debounced submit, so the
 *   form is submitted again;
 * - otherwise something else changed the search (for example removing the search badge), and the field takes the
 *   value from the response.
 */
export default class extends Controller {
    static targets = ['input'];

    connect() {
        this.onFrameRender = this.syncFromResponse.bind(this);
        this.onSubmit = this.rememberSubmitted.bind(this);
        document.addEventListener('turbo:frame-render', this.onFrameRender);
        this.element.addEventListener('submit', this.onSubmit);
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
        if (!this.hasInputTarget || !event.target.contains(this.element)) {
            return;
        }

        const url = event.detail?.fetchResponse?.response?.url;
        if (!url) {
            return;
        }

        const value =
            new URL(url, window.location.href).searchParams.get(this.inputTarget.name) ?? '';
        if (this.inputTarget.value === value) {
            return;
        }

        if (this.inputTarget.value !== this.submittedValue) {
            this.element.requestSubmit();

            return;
        }

        this.inputTarget.value = value;
        this.submittedValue = value;
    }
}
