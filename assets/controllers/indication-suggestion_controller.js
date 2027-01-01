import { Controller } from '@hotwired/stimulus';

/*
 * Indication review: picking a suggestion fills the target field and its hidden id.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['label', 'id'];

    pick(event) {
        const choice = event.currentTarget;

        this.labelTarget.value = choice.dataset.label;
        // Clears the error of a text that matched no entry.
        this.labelTarget.dispatchEvent(new Event('input'));
        this.idTarget.value = choice.value;
    }
}
