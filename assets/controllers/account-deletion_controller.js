import { Controller } from '@hotwired/stimulus';

/*
 * Account deletion form (#1575), built like the key change form: the button stays disabled until the
 * username is typed exactly. It opens a confirmation modal; the modal's button submits the form. The
 * server checks the username, the password and the code again.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['form', 'name', 'submit'];

    static values = {
        username: String,
    };

    connect() {
        this.update();
    }

    update() {
        this.submitTarget.disabled = this.nameTarget.value.trim() !== this.usernameValue;
    }

    // show.bs.modal: an incomplete form shows its validation messages instead of the modal.
    prepare(event) {
        if (!this.formTarget.reportValidity()) {
            event.preventDefault();
        }
    }
}
