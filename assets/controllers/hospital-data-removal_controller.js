import { Controller } from '@hotwired/stimulus';

/*
 * Removal of a hospital's data (#1539), built like the key change form: the button stays disabled until the
 * hospital name is typed exactly. It opens a confirmation modal; the modal's button submits the form. The
 * server checks the name again.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['form', 'name', 'submit'];

    static values = {
        hospitalName: String,
    };

    connect() {
        this.update();
    }

    update() {
        this.submitTarget.disabled = this.nameTarget.value.trim() !== this.hospitalNameValue.trim();
    }

    // show.bs.modal: an incomplete form shows its validation messages instead of the modal.
    prepare(event) {
        if (!this.formTarget.reportValidity()) {
            event.preventDefault();
        }
    }
}
