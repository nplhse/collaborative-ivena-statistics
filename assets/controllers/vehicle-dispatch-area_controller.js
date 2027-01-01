import { Controller } from '@hotwired/stimulus';

/*
 * Vehicle review: picking a candidate selects its dispatch centre. The option to take the dispatch centre over for the
 * whole code shows only while one is selected.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['area', 'applyToCode'];

    connect() {
        this.toggleApplyToCode();
    }

    pick(event) {
        this.areaTarget.value = event.currentTarget.value;
        this.toggleApplyToCode();
    }

    toggleApplyToCode() {
        if (this.hasApplyToCodeTarget) {
            this.applyToCodeTarget.classList.toggle('d-none', '' === this.areaTarget.value);
        }
    }
}
