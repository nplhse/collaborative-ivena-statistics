import { Controller } from '@hotwired/stimulus';

/*
 * Tells the user after a submission that the server is working, and disables the submit button until the next page
 * loads. For forms without Turbo whose answer can take a moment. A submission another handler stopped shows nothing.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['message', 'button'];

    show(event) {
        if (event.defaultPrevented) {
            return;
        }

        this.messageTarget.hidden = false;
        // A button disabled during the event would not be part of the submission.
        window.setTimeout(() => {
            this.buttonTarget.disabled = true;
        }, 0);
    }

    // The browser can restore the submitted page as it was when the user goes back.
    reset() {
        this.messageTarget.hidden = true;
        this.buttonTarget.disabled = false;
    }
}
