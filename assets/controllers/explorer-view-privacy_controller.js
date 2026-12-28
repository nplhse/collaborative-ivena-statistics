import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
/**
 * Asks before a view that public pages show is made private (#1801).
 *
 * Listens on the window in the capture phase: Bootstrap closes the dialog in the capture phase of the document, so a
 * listener inside the dialog would be too late to keep it open.
 */
export default class extends Controller {
    static targets = ['submit'];

    static values = {
        message: String,
    };

    confirm(event) {
        if (!this.submitTarget.contains(event.target)) {
            return;
        }

        const isPrivate = this.element.querySelector(
            'input[type="radio"][value="private"]:checked',
        );
        if (isPrivate && !window.confirm(this.messageValue)) {
            event.preventDefault();
            event.stopPropagation();
        }
    }
}
